"""Quiescent schema/code reload inside the existing Development HTTP supervisor."""
from pathlib import Path
import subprocess,time,concurrent.futures
import dev_policy
from command_lock import command_lock
class BackendReload:
 def __init__(self,p):
  self.p=p;self.accepted=dev_policy.source_state(p);self.target=None;self.failed=None;self.protected_block=False;self.force=False;self.future=None;self.next=0;self.count=0;self.pool=concurrent.futures.ThreadPoolExecutor(max_workers=1);self.info={'status':'ready','reloads':0}
 def compile(self,target):
  # Same Windows byte-range lock as PHP flock: finish any admission already
  # inside the guard, then drain its markers before touching compiled caches.
  with command_lock(Path(self.p['runtime'])/'admission.lock',timeout=2,action='Development cache reload'):
   deadline=time.monotonic()+60
   while list((Path(self.p['runtime'])/'active').glob('*.json')):
    if time.monotonic()>=deadline:raise RuntimeError('Development drain deadline; no forced reload')
    time.sleep(.1)
   self.compile_quiescent(target)
 def compile_quiescent(self,target):
  changed=[f for f in target if self.accepted.get(f)!=target[f]]
  log=Path(self.p['runtime'])/'development-compile.log'
  with log.open('wb')as output:
   dev_policy.syntax(self.p,changed)
   subprocess.run([self.p['php'],str(dev_policy.ROOT/'ops/runtime/compile.php'),self.p['_file'],'--development-backend'],stdout=output,stderr=output,check=True,timeout=30,creationflags=0x08000000)
 def poll(self):
  if time.monotonic()<self.next:return self.info
  self.next=time.monotonic()+1
  try:dev_policy.check('backend',self.p)
  except Exception as error:
   self.protected_block=True;self.info={'status':'blocked','reason':str(error),'reloads':self.count};return self.info
  current=dev_policy.source_state(self.p)
  if self.future:
   if not self.future.done():return self.info
   try:self.future.result()
   except Exception as error:
    changed=[str(Path(f).relative_to(dev_policy.ROOT))for f in self.target if self.accepted.get(f)!=self.target[f]]
    detail=str(error)if isinstance(error,RuntimeError)else'Schema/config compilation failed after changes: '+', '.join(changed)+'; inspect private development-compile.log'
    self.failed=self.target;self.info={'status':'blocked','reason':detail,'reloads':self.count};self.future=None;return self.info
   self.future=None;self.accepted=self.target;self.failed=None;self.count+=1
  if self.protected_block:self.protected_block=False;self.failed=None;self.force=True
  if current==self.failed:return self.info
  if current!=self.accepted or self.force:
   if self.info.get('status')!='quiescing':
    self.info={'status':'quiescing','reason':'Close admissions before draining source reload','reloads':self.count};return self.info
   self.info={'status':'quiescing','reason':'Development source changed; waiting for admitted requests','reloads':self.count}
   if not list((Path(self.p['runtime'])/'active').glob('*.json')):
    self.target=current;self.force=False;self.future=self.pool.submit(self.compile,current);self.info={'status':'compiling','reloads':self.count}
   return self.info
  self.info={'status':'ready','reloads':self.count};return self.info
 def close(self):self.pool.shutdown(wait=True)
