"""Focused persistence and failed-start cleanup tests; no live process touched."""
from pathlib import Path
import sys,tempfile,json,unittest,hashlib
from unittest.mock import patch,Mock
ROOT=Path(__file__).resolve().parents[1];sys.path[:0]=[str(ROOT/'ops'),str(ROOT/'ops/runtime')]
from aof_verify import snapshot,verify
import main_local

def resp(*args):
 args=[x if isinstance(x,bytes)else str(x).encode()for x in args]
 return b'*'+str(len(args)).encode()+b'\r\n'+b''.join(b'$'+str(len(x)).encode()+b'\r\n'+x+b'\r\n'for x in args)

class AofTests(unittest.TestCase):
 def setUp(self):
  self.temp=tempfile.TemporaryDirectory(dir=ROOT/'.codex-artifacts');self.root=Path(self.temp.name)
  self.s={k:{'namespace':'main-local-demo-v2-'+k,'epoch':'epoch-preserved'}for k in ['limiter','sessions']}
  self.db={};raw=b''
  for kind,tail,fmt in [('limiter','ledger','quota-hash-v2'),('sessions','registry','session-hash-v2')]:
   prefix=('vto:'+self.s[kind]['namespace']+':').encode();self.db[prefix+b'ready']=b'epoch-preserved';self.db[prefix+tail.encode()]={b'@count':b'0',b'@format':fmt.encode()}
   raw+=resp('SET',prefix+b'ready','epoch-preserved')+resp('HSET',prefix+tail.encode(),'@count','0','@format',fmt)
  self.data=self.root/'data/appendonlydir';self.data.mkdir(parents=True)
  base=(ROOT/'ops/runtime/private/main-local-redis/data/appendonlydir/appendonly.aof.1.base.rdb').read_bytes();(self.data/'base.rdb').write_bytes(base)
  (self.data/'appendonly.aof.manifest').write_text('file base.rdb seq 1 type b\nfile incr.aof seq 1 type i\n')
  (self.root/'settings.json').write_text(json.dumps(self.s));self.expected=snapshot(self.db,self.s)|{'aof_bytes':len(base)+len(raw)}
  (self.root/'checkpoint.json').write_text(json.dumps(self.expected));self.f=self.data/'incr.aof';self.f.write_bytes(raw)
  self.p={'redis_settings_path':str(self.root/'settings.json'),'redis_checkpoint':str(self.root/'checkpoint.json'),'redis_data':str(self.root/'data')}
 def tearDown(self):self.temp.cleanup()
 def append(self,raw):self.f.write_bytes(self.f.read_bytes()+raw)
 def live(self):return snapshot(self.db,self.s)|{'aof_bytes':(self.data/'base.rdb').stat().st_size+self.f.stat().st_size}
 def test_replay_suffix_after_old_checkpoint_and_pin_prefix(self):
  key=('vto:'+self.s['sessions']['namespace']+':registry').encode();self.db[key].update({b'@count':b'1',b's:session-kept':b'\x83\x00'})
  self.append(resp('HSET',key,'@count','1','s:session-kept',b'\x83\x00'))
  proof=verify(self.p,self.live());self.assertEqual(proof['prefix_bytes'],self.f.stat().st_size)
  checkpoint=self.live()|{'aof':proof};Path(self.p['redis_checkpoint']).write_text(json.dumps(checkpoint));verify(self.p,self.live())
  self.f.write_bytes(self.f.read_bytes().replace(b'epoch-preserved',b'epoch-different',1))
  with self.assertRaisesRegex(RuntimeError,'prefix changed'):verify(self.p,self.live())
 def test_truncation_and_incomplete_transaction_refused(self):
  self.append(resp('MULTI'))
  with self.assertRaisesRegex(RuntimeError,'Incomplete'):verify(self.p,self.live())
  self.append(b'*2\r\n$4\r\nHSET\r\n$99\r\nx')
  with self.assertRaisesRegex(RuntimeError,'Truncated'):verify(self.p,self.live())
 def test_loaded_state_mismatch_refused(self):
  live=self.live();live['digest']='0'*64
  with self.assertRaisesRegex(RuntimeError,'Loaded Redis differs'):verify(self.p,live)
 def test_unknown_reset_operation_refused(self):
  self.append(resp('FLUSHDB'))
  with self.assertRaisesRegex(RuntimeError,'Unsupported AOF operation'):verify(self.p,self.live())
 def test_failed_recovery_never_overwrites_checkpoint(self):
  control=self.root/'control';control.mkdir();runtime=self.root/'http';runtime.mkdir();cp=Path(self.p['redis_checkpoint']);before=cp.read_bytes()
  p=self.p|{'_file':'fixture','control':str(control),'runtime':str(runtime),'ports':{'backend':8256},'_backend_dev':True,'redis_port':6382,'memurai':'fixture.exe','redis_config':'fixture.conf','redis_owner_state':str(control/'redis-owner.json'),'php':'php'}
  mem=Mock(pid=123);mem.poll.return_value=None
  with patch.object(main_local,'validate'),patch.object(main_local,'identity'),patch.object(main_local,'psrows',return_value=[]),patch.object(main_local,'port',side_effect=[False,False,True,False]),patch.object(main_local,'owner',return_value={'CreationDate':'fixture'}),patch.object(main_local.subprocess,'Popen',return_value=mem),patch.object(main_local.subprocess,'run'),patch.object(main_local,'MemoryJob'),patch.object(main_local,'store',side_effect=RuntimeError('persistence rejected'))as store:
   with self.assertRaisesRegex(RuntimeError,'persistence rejected'):main_local.supervise(p)
   self.assertEqual(store.call_args_list,[__import__('unittest.mock',fromlist=['call']).call(p,'recover')])
  self.assertEqual(cp.read_bytes(),before)

if __name__=='__main__':unittest.main(verbosity=2)
