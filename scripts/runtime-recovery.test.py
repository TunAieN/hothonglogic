"""Focused fault tests. No operating processes/data are touched."""
from pathlib import Path
import sys,unittest,json,subprocess,tempfile,time,os
from unittest.mock import patch
sys.path[:0]=[str(Path(__file__).resolve().parents[1]/'ops'),str(Path(__file__).resolve().parents[1]/'ops/runtime')]
import process_inventory as inventory
from health_state import HealthState
from recovery import apache_plan, matching_owner, RetainedRedis
from process_identity import descendant_ids
import main_local
import runtime as engine

class RuntimeTests(unittest.TestCase):
 def test_probe_timeout_reports_stage_and_keeps_eight_second_budget(self):
  with tempfile.TemporaryDirectory(dir=Path(__file__).resolve().parents[1]/'.codex-artifacts')as folder:
   (Path(folder)/'probe-progress.json').write_text(json.dumps({'stage':'mysql'}))
   p={'runtime':folder,'php':'php','_file':'fixture.json'}
   with patch.object(engine,'output',side_effect=subprocess.TimeoutExpired('fixture',8))as output:
    with self.assertRaisesRegex(RuntimeError,'exceeded 8s at mysql'):engine.check(p)
    self.assertEqual(output.call_args.kwargs['timeout'],8)
 def test_startup_reservation_reused_pid_does_not_block_a_dead_owner(self):
  with tempfile.TemporaryDirectory(dir=Path(__file__).resolve().parents[1]/'.codex-artifacts')as folder:
   file=Path(folder)/'starting.json';file.write_text(json.dumps({'pid':9,'mode':'backend-development'}));os.utime(file,(1,1))
   rows=[{'ProcessId':9,'CommandLine':'unrelated.exe','CreationDate':'2026-12-13T01:00:00+00:00'}]
   with patch.object(main_local,'psrows',return_value=rows):
    self.assertIsNone(main_local.startup_pending({'control':folder,'_file':'fixture.json'}))
 def test_parent_pid_reuse_never_enrolls_old_process_family(self):
  old='2026-12-12T01:00:00+00:00';new='2026-12-13T01:00:00+00:00'
  rows=[{'ProcessId':5,'ParentProcessId':1,'CreationDate':new},{'ProcessId':6,'ParentProcessId':5,'CreationDate':new},{'ProcessId':7,'ParentProcessId':6,'CreationDate':old},{'ProcessId':8,'ParentProcessId':7,'CreationDate':old}]
  self.assertEqual(descendant_ids(rows,{5}),{5,6})
 def test_reused_owner_newer_than_metadata_is_archived_not_stopped(self):
  row={'ProcessId':9,'CommandLine':'unrelated.exe','CreationDate':'2026-12-13T01:00:00+00:00'}
  self.assertIsNone(matching_owner([row],9,'profile.json',0))
  with self.assertRaisesRegex(RuntimeError,'PID was reused'):
   matching_owner([row],9,'profile.json',9999999999)
 def test_retained_process_rejects_reused_creation_identity(self):
  with self.assertRaisesRegex(RuntimeError,'PID reused'):
   RetainedRedis({'memurai':sys.executable},{'pid':os.getpid(),'creation_date':'2000-01-01T00:00:00+00:00'})
 def test_coordinator_keeps_degraded_health_fail_closed(self):
  with tempfile.TemporaryDirectory(dir=Path(__file__).resolve().parents[1]/'.codex-artifacts')as folder:
   root=Path(folder);control=root/'control';http=root/'http';control.mkdir();http.mkdir()
   p={'control':str(control),'runtime':str(http),'_file':'fixture-profile.json','ports':{'backend':8256},'http_mode':'development'}
   (control/'coordinator.json').write_text(json.dumps({'pid':10,'ready':True}),encoding='utf-8')
   (http/'state.json').write_text(json.dumps({'supervisor_pid':11,'ready':False,'mode':'backend-development'}),encoding='utf-8')
   rows=[{'ProcessId':i,'CommandLine':'python _supervise --profile fixture-profile.json'}for i in [10,11]]
   with patch.object(main_local,'psrows',return_value=rows):
    for heartbeat,health in [(time.time()-30,{'pass':True}),(time.time(),{'pass':False,'reason':'health_verification_failed','error_type':'TimeoutExpired'})]:
     (http/'supervisor.json').write_text(json.dumps({'epoch_seconds':heartbeat,'admissions':False,'health':health}),encoding='utf-8')
     result=main_local.health(p);self.assertEqual(result['status'],'DEGRADED');self.assertFalse(result['ready'])
 def test_unicode_and_corrupt_transport(self):
  value=[{'ProcessId':12,'ParentProcessId':1,'CreationDate':'2026-12-12T01:00:00+00:00','CommandLine':'Nhân viên 中文 😀'}]
  with patch.object(subprocess,'run',return_value=subprocess.CompletedProcess([],0,json.dumps(value,ensure_ascii=False).encode('utf-8'),b'')):
   self.assertEqual(inventory.processes(),value)
  for payload in [b'\x83',b'not-json',b'{}',b'[{"ProcessId":"12"}]']:
   with patch.object(subprocess,'run',return_value=subprocess.CompletedProcess([],0,payload,b'')):
    with self.assertRaisesRegex(RuntimeError,'ownership not verified'):inventory.processes()
 def test_timeout_and_health_retry(self):
  with patch.object(subprocess,'run',side_effect=subprocess.TimeoutExpired('fixture',1)):
   with self.assertRaisesRegex(RuntimeError,'timed out'):inventory.processes()
  state=HealthState()
  self.assertTrue(state.verify(lambda:{'pass':True})['pass']);self.assertTrue(state.ok)
  def timeout():raise subprocess.TimeoutExpired('fixture',1)
  self.assertFalse(state.verify(timeout)['pass']);self.assertFalse(state.ok)
  self.assertFalse(state.verify(lambda:{'pass':False})['pass']);self.assertFalse(state.ok)
  self.assertTrue(state.verify(lambda:{'pass':True})['pass']);self.assertTrue(state.ok)
 def test_ownership_and_pid_reuse_fail_closed(self):
  with self.assertRaisesRegex(RuntimeError,'PID was reused'):
   matching_owner([{'ProcessId':9,'CommandLine':'unrelated.exe'}],9,'profile.json')
  with self.assertRaisesRegex(RuntimeError,'unverified ownership'):
   apache_plan([],r'C:\apache\httpd.exe',r'C:\qa\apache.conf',{5})
 def test_exact_apache_config(self):
  row={'ProcessId':5,'ParentProcessId':1,'Name':'httpd.exe','ExecutablePath':r'C:\apache\httpd.exe','CommandLine':r'"C:\apache\httpd.exe" -f "C:\qa\apache.conf"','CreationDate':'2026-12-12T01:00:00+00:00'}
  self.assertEqual(apache_plan([row],r'C:\apache\httpd.exe',r'C:\qa\apache.conf',{5}),[row])
  with self.assertRaisesRegex(RuntimeError,'executable identity'):
   apache_plan([{**row,'ExecutablePath':r'C:\other\httpd.exe'}],r'C:\apache\httpd.exe',r'C:\qa\apache.conf',{5})
  child={**row,'ProcessId':6,'ParentProcessId':5,'CreationDate':'2026-12-11T01:00:00+00:00'}
  with self.assertRaisesRegex(RuntimeError,'parent PID reused'):
   apache_plan([row,child],r'C:\apache\httpd.exe',r'C:\qa\apache.conf',{5,6})

if __name__=='__main__':unittest.main(verbosity=2)
