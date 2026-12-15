"""Windows-native LOCAL/QA coordinator. No installation, reset, migration or main switch."""
from pathlib import Path
import argparse,json,subprocess,sys,os,time,socket,uuid,hashlib,shutil,webbrowser,msvcrt
from contextlib import ExitStack
from command_lock import command_lock
# Structured subprocess pipes must not inherit a Windows ANSI code page.
for _stream in [sys.stdout,sys.stderr]:
 if hasattr(_stream,'reconfigure'):_stream.reconfigure(encoding='utf-8',errors='strict')
os.environ['PYTHONIOENCODING']='utf-8:strict'
HIDDEN=0x08000000
def read(p):
 # Antivirus/indexing or a concurrent atomic replace may briefly deny sharing on
 # Windows. Never accept stale data: retry the same file for a bounded interval,
 # then propagate failure so admissions close and owned services drain as before.
 deadline=time.monotonic()+1.5
 while True:
  try:return json.loads(Path(p).read_text(encoding='utf-8-sig'))
  except PermissionError:
   if time.monotonic()>=deadline:raise
   time.sleep(.02)
def write(p,s):
 p=Path(p);q=p.with_name(p.name+'.'+uuid.uuid4().hex+'.tmp');q.write_text(json.dumps(s,indent=2));deadline=time.monotonic()+1.5;retries=0
 try:
  while True:
   try:os.replace(q,p);return retries
   except OSError as error:
    if getattr(error,'winerror',None) not in (5,32,33) or time.monotonic()>=deadline:raise
    retries+=1;time.sleep(.02)
 finally:
  if q.exists():q.unlink()
def port(n):
 with socket.socket() as s:return s.connect_ex(('127.0.0.1',n))==0
def run(args,**kw):return subprocess.run([str(x) for x in args],creationflags=HIDDEN,check=True,**kw)
def capture(args,**kw):return subprocess.check_output([str(x) for x in args],creationflags=HIDDEN,text=True,encoding='utf-8',errors='strict',**kw)
def sha(p):
 with Path(p).open('rb') as f:return hashlib.file_digest(f,'sha256').hexdigest()
def env(p):
 assert p['scope']=='qa' and p['db_port']==3311 and p['db_name']=='logistics_system_test'
 assert p['ports']=={'backend':8256,'admin':8284,'customer':8283}
 assert p['bind']=='127.0.0.1' and p['redis_port']==6382
 assert sha(p['memurai'])==p['memurai_sha256'],'Memurai binary changed'
 gate=Path(p['release_gate_file']);assert sha(gate)==p['release_gate_sha256'],'Release verification gate changed'
 base=gate.parent.resolve()
 for entry in read(gate)['files']:
  file=(base/entry['path']).resolve()
  if not file.is_relative_to(base) or sha(file)!=entry['sha256']:raise RuntimeError('Release runtime/dependency/build checksum mismatch')
 for disk in ['C:/','E:/']:
  if shutil.disk_usage(disk).free<3*1024**3:raise RuntimeError('Disk safety minimum3GiB not met')
def psrows():
 from process_inventory import processes
 return processes()
def owner(pid,marker,rows=None):
 x=next((x for x in (psrows() if rows is None else rows) if x['ProcessId']==pid),None)
 if not x or marker not in (x['CommandLine'] or ''):raise RuntimeError('Ownership mismatch; no process stopped')
 return x
def runtime(p,action):
 if action=='start'and p.get('http_mode')=='backend-development':action='backend-development'
 if action=='start' and p.get('_frontend_dev'):action='frontend-development'
 return capture([sys.executable,p['runtime_tool'],action,'--profile',p['_file'],'--no-browser'],timeout=95)
def redis(p,mode='state'):
 args=[p['php'],p['redis_state_helper'],'storage']
 if mode!='state':args.append(mode)
 return capture(args,timeout=15)
def expected_path(p):return Path(p['local_control'])/'last-accepted-redis.json'
def accepted(p):return read(expected_path(p))
def verify_and_pin(p):
 state=json.loads(redis(p));before=accepted(p)
 if any(state[k]!=before[k] for k in ['digest','index','registry','hot_used']):raise RuntimeError('Namespace differs from accepted checkpoint; no reset or automatic recovery')
 run([p['php'],p['redis_pin_helper'],state['digest']],capture_output=True,timeout=15)
 write(Path(p['local_control'])/'recovery-last.json',{'verified':True,'digest':state['digest'],'limiter':state['index'],'registry':state['registry'],'explicit_pin_after_full_verification':True,'reset':False,'time':time.time()})
def http_ready(p):
 v=Path(p['runtime']);s=read(v/'state.json');owner(s['supervisor_pid'],p['_file']);h=read(v/'supervisor.json')
 reload=h.get('development_reload',{})
 allowed_reload=s.get('mode')=='backend-development'and reload.get('status')in ['compiling','quiescing','blocked']
 if (not h.get('admissions')and not allowed_reload) or abs(time.time()-h.get('epoch_seconds',0))>10 or (v/'pause').exists() or (v/'stop').exists():raise RuntimeError('HTTP supervisor admission/heartbeat is not ready')
 return s
def inspect(p):
 state=read(Path(p['local_control'])/'coordinator.json');owner(state['pid'],p['_file']);http_ready(p)
 h=json.loads(capture([p['php'],Path(p['runtime_tool']).with_name('probe.php'),p['_file']],timeout=12))
 if not h.get('pass'):raise RuntimeError('DB/Redis/session/config gate failed')
 return {'status':'RUNNING' if state.get('ready') else 'STARTING','scope':'LOCAL_QA_ONLY','database':h['database'],'counts':h['counts'],'aof_write_status':h['aof_write_status'],'urls':{'admin':'http://127.0.0.1:8284','customer':'http://127.0.0.1:8283','backend':'http://127.0.0.1:8256/__runtime_health/'},'coordinator_pid':state['pid'],'owned_processes':state.get('processes',[]),'warnings':h['warnings']}
def supervise(p):
 sys.path.insert(0,str(Path(p['runtime_tool']).parent));from win_resources import MemoryJob,memory
 env(p);control=Path(p['local_control']);children=[];mysql=None;mem=None;job=None;started_http=False;state={'pid':os.getpid(),'ready':False,'processes':[],'time':time.time()};write(control/'coordinator.json',state)
 try:
  ports=[p['ports']['backend']]if p.get('http_mode')=='backend-development'else p['ports'].values()
  if any(port(n) for n in ports) or port(6382):raise RuntimeError('Profile port occupied; no unrelated process stopped')
  for name in ['stop','pause']:
   f=control/name
   if f.exists():f.unlink()
  if not port(3310):raise RuntimeError('Operating MySQL3310 is absent; no service started automatically')
  if p.get('require_existing_qa_mysql')and not port(3311):raise RuntimeError('Shared QA MySQL must already be running; this profile cannot own/start/stop it')
  if not port(3311):
   log=(control/'mysql-console.log').open('ab');mysql=subprocess.Popen([p['mysqld'],'--defaults-file='+p['qa_mysql_config'],'--event-scheduler=OFF','--console'],stdout=log,stderr=log,creationflags=HIDDEN);log.close();children.append(mysql)
   state['processes'].append({'kind':'mysql_qa','pid':mysql.pid,'config':p['qa_mysql_config']})
   for _ in range(150):
    if port(3311):break
    if mysql.poll() is not None:raise RuntimeError('Owned QA MySQL did not start')
    time.sleep(.2)
   else:raise RuntimeError('QA MySQL startup timeout')
  log=(control/'memurai-console.log').open('ab');mem=subprocess.Popen([p['memurai'],p['redis_config']],stdout=log,stderr=log,creationflags=HIDDEN);log.close();children.append(mem);job=MemoryJob(mem,128)
  state['processes'].append({'kind':'memurai_qa','pid':mem.pid,'config':p['redis_config']});write(control/'coordinator.json',state)
  for _ in range(100):
   if port(6382):break
   if mem.poll() is not None:raise RuntimeError('Owned Memurai did not start; license/config evidence in private console')
   time.sleep(.1)
  else:raise RuntimeError('Memurai startup timeout')
  verify_and_pin(p);p['redis_pid']=mem.pid;write(p['_file'],{k:v for k,v in p.items() if not k.startswith('_')})
  runtime(p,'start');started_http=True;state['ready']=True;write(control/'coordinator.json',state)
  while not(control/'stop').exists():
   http_ready(p)
   if any(c.poll() is not None for c in children):raise RuntimeError('Owned storage process exited; admission must stop')
   metrics=memory(mem.pid)
   if max(metrics['peak'],metrics['private_commit'])>=128*1024**2:raise RuntimeError('Redis resource boundary128MiB')
   if read(Path(p['runtime'])/'supervisor.json').get('development_reload',{}).get('status')in ['compiling','quiescing']:time.sleep(1);continue
   h=json.loads(capture([p['php'],Path(p['runtime_tool']).with_name('probe.php'),p['_file']],timeout=12))
   if not h.get('pass'):raise RuntimeError('Persistence/readiness/session capacity safety gate failed')
   write(control/'monitor-last.json',{'pass':True,'time':time.time(),'redis_resource':metrics,'counts':h['counts'],'aof_bytes':h['aof_bytes'],'warnings':h['warnings']});time.sleep(5)
 except Exception as e:
  write(control/'failure.json',{'error':str(e),'time':time.time(),'automatic_reset':False});raise
 finally:
  # Close application admission and drain before storage, never force unrelated processes.
  if started_http or (Path(p['runtime'])/'state.json').exists():runtime(p,'stop')
  if mem and mem.poll() is None:
   owner(mem.pid,p['redis_config']);checkpoint=json.loads(redis(p));write(expected_path(p),checkpoint)
   subprocess.run([p['php'],p['redis_state_helper'],'storage','stop'],capture_output=True,creationflags=HIDDEN);mem.wait(timeout=20)
   if port(6382):raise RuntimeError('Redis shutdown not verified')
   write(control/'aof-last-stopped.json',{'files':{str(x):sha(x) for x in Path(p['redis_data']).rglob('*') if x.is_file()},'digest':checkpoint['digest'],'time':time.time()})
  if job:job.close()
  if mysql and mysql.poll() is None:
   owner(mysql.pid,p['qa_mysql_config'])
   run(['C:/Program Files/PowerShell/7/pwsh.exe','-NoProfile','-File',p['qa_mysql_shutdown_helper']],capture_output=True,timeout=20);mysql.wait(timeout=20)
   if port(3311):raise RuntimeError('QA MySQL shutdown not verified')
  (control/'coordinator.json').unlink(missing_ok=True)
def main():
 with ExitStack() as leases:return command_main(leases)

def command_main(leases):
 q=argparse.ArgumentParser();q.add_argument('action',choices=['start','stop','health','restart','_supervise']);q.add_argument('--profile',required=True);q.add_argument('--no-browser',action='store_true');q.add_argument('--frontend-dev',action='store_true');args=q.parse_args();p=read(args.profile);p['_file']=str(Path(args.profile).resolve())
 p.pop('_frontend_dev',None)
 if args.frontend_dev:p['_frontend_dev']=True
 if args.action=='stop':
  assert p['scope']=='qa' and p['db_port']==3311 and p['db_name']=='logistics_system_test','QA-only stop profile required'
 else:env(p)
 control=Path(p['local_control']);control.mkdir(parents=True,exist_ok=True);f=control/'coordinator.json'
 if args.action=='_supervise':return supervise(p)
 if args.action!='health':leases.enter_context(command_lock(control/'command.lock',action='qa '+args.action))
 if args.action in ['stop','restart']:
  if f.exists():
   s=read(f);owner(s['pid'],p['_file']);(control/'stop').write_text('explicit owner requested drain and graceful shutdown')
   end=time.monotonic()+100
   while f.exists() and time.monotonic()<end:time.sleep(.2)
   if f.exists():raise RuntimeError('Drain incomplete; no force stop performed')
  if args.action=='stop':print('Owned QA HTTP/Redis/MySQL stopped; operating MySQL3310 unchanged');return
 if args.action=='health':print(json.dumps(inspect(p),ensure_ascii=False));return
 if f.exists():
  print(json.dumps(inspect(p),ensure_ascii=False))
  if not args.no_browser:
   for n in [8284,8283]:webbrowser.open('http://127.0.0.1:'+str(n))
  return
 command=[sys.executable,str(Path(__file__).resolve()),'_supervise','--profile',p['_file']]
 if args.frontend_dev:command+=['--frontend-dev']
 log=(control/'coordinator.log').open('ab');proc=subprocess.Popen(command,stdout=log,stderr=log,creationflags=HIDDEN);log.close()
 # Child HTTP command has a95s budget, plus storage recovery/validation.
 end=time.monotonic()+140
 while time.monotonic()<end:
  if proc.poll() is not None:raise RuntimeError('Native startup failed; inspect private coordinator/failure log')
  if f.exists() and read(f).get('ready'):
   print(json.dumps(inspect(read(p['_file'])|{'_file':p['_file']}),ensure_ascii=False))
   if not args.no_browser:
    for n in [8284,8283]:webbrowser.open('http://127.0.0.1:'+str(n))
   return
  time.sleep(.2)
 raise RuntimeError('Startup deadline; inspect owned state before retry')
if __name__=='__main__':
 try:main()
 except KeyboardInterrupt:print('QA runtime command cancelled; inspect health before retry.',file=sys.stderr);sys.exit(130)
