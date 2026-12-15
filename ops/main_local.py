"""Owner-gated optimized main/local runtime; never migrates or initializes persistence."""
from pathlib import Path
import argparse,json,subprocess,sys,time,shutil,webbrowser,re,os
from contextlib import ExitStack
from native_local import read,write,owner,command_lock,port,sha,psrows,HIDDEN
sys.path.insert(0,str(Path(__file__).resolve().parent/'runtime'))
import runtime as engine
from win_resources import MemoryJob,memory

def store(p,action='state'):
 return json.loads(subprocess.check_output([p['php'],str(Path(__file__).with_name('runtime')/'main-store.php'),p['_file'],action],creationflags=HIDDEN,timeout=15,text=True,encoding='utf-8',errors='strict'))

def http(p,action):
 if action=='start' and p.get('http_mode')=='development':action='backend-development'if p.get('_backend_dev')else('frontend-development'if p.get('_frontend_dev')else'development')
 return subprocess.check_output([sys.executable,p['runtime_tool'],action,'--profile',p['_file'],'--no-browser'],creationflags=HIDDEN,timeout=85,text=True,encoding='utf-8',errors='strict')

def identity(p):
 code="require $argv[1].'/vendor/autoload.php'; $e=Dotenv\\Dotenv::parse(file_get_contents($argv[2])); $d=new PDO('mysql:host=127.0.0.1;port=3310;dbname=logistics_system',$e['DB_USERNAME'],$e['DB_PASSWORD'],[PDO::ATTR_TIMEOUT=>2]); echo json_encode($d->query('SELECT DATABASE() db,@@port port,CURRENT_USER() account')->fetch(PDO::FETCH_ASSOC));"
 x=json.loads(subprocess.check_output([p['php'],'-r',code,p['backend'],p['source_env_path']],stderr=subprocess.DEVNULL,creationflags=HIDDEN,timeout=8,text=True,encoding='utf-8',errors='strict'))
 if x!={'db':p['db_name'],'port':3310,'account':p['db_user']+'@127.0.0.1'}:raise RuntimeError('Physical database identity mismatch')
 return x

def competing_php_writer(command):
 return bool(re.search(r'\bartisan["\x27]?\s+(?:serve|queue:work|schedule:work)(?:\s|$)',command.replace('\\','/').lower()))

def validate(p):
 # This must precede every process launch, config compilation or DB connection.
 engine.main_gates(p)
 if p.get('usage_purpose')!='development_testing_demo' or p.get('memurai_edition')!='developer':raise RuntimeError('Only owner-declared dev/testing/demo profile is implemented')
 if p.get('http_mode','optimized') not in ['optimized','development']:raise RuntimeError('Unapproved HTTP engine mode')
 if p['redis_port']!=6381 or sha(p['memurai'])!=p['memurai_sha256']:raise RuntimeError('Native Redis binary/port identity')
 settings=read(p['redis_settings_path'])
 for kind in ['limiter','sessions']:settings[kind].pop('run_id',None)
 import hashlib
 if hashlib.sha256(json.dumps(settings,sort_keys=True,separators=(',',':')).encode()).hexdigest()!=p['redis_settings_identity_sha256']:raise RuntimeError('Redis namespace/epoch/ACL identity changed')
 for item in p['immutable_files']:
  if sha(item['path'])!=item['sha256']:raise RuntimeError('Approved source/env/ACL/config checksum changed')
 for d in ['C:/','E:/']:
  if shutil.disk_usage(d).free<3*1024**3:raise RuntimeError('Disk headroom below3GiB')
 if sum(x.stat().st_size for x in Path(p['redis_data']).rglob('*') if x.is_file())>=900*1024**2:raise RuntimeError('Retained Redis disk limit')
 if not Path(p['redis_checkpoint']).is_file():raise RuntimeError('Verified persistence checkpoint required; bootstrap/reset is forbidden')
 if not (Path(p['runtime'])/'activation-receipt.json').exists() and not engine.operational_fallback(p):
  approval=read(p['approval_file']);proof=read(approval['gates']['backup_restore']['evidence'])
  import datetime
  stamp=datetime.datetime.fromisoformat(proof['created_Asia_Bangkok']).timestamp()
  if not 0<=time.time()-stamp<=p['initial_backup_max_age_seconds']:raise RuntimeError('Initial switch backup/restore proof expired; refresh safely before activation')

def health(p):
 file=Path(p['control'])/'coordinator.json'
 if not file.exists():raise RuntimeError('Main/local is stopped; no ready URL. START requires final owner approval and all gates')
 rows=psrows();s=read(file);owner(s['pid'],p['_file'],rows)
 v=Path(p['runtime']);h=read(v/'supervisor.json');state=read(v/'state.json');owner(state['supervisor_pid'],p['_file'],rows)
 dev=state['mode']=='backend-development';reload=h.get('development_reload')
 if dev and s.get('ready')and abs(time.time()-h.get('epoch_seconds',0))>10:return {'status':'DEGRADED','mode':state['mode'],'ready':False,'reason':'supervisor_heartbeat_stale','coordinator_pid':s['pid'],'retry_seconds':5}
 if dev and reload and s.get('ready')and abs(time.time()-h.get('epoch_seconds',0))<=10 and reload['status']!='ready':return {'status':'DEVELOPMENT_BLOCKED','mode':state['mode'],'ready':False,'development_reload':reload,'coordinator_pid':s['pid'],'ports':{'backend':p['ports']['backend']}}
 if dev and s.get('ready')and abs(time.time()-h.get('epoch_seconds',0))<=10 and h.get('health',{}).get('reason')=='health_verification_failed':return {'status':'DEGRADED','mode':state['mode'],'ready':False,'reason':'health_verification_failed','error_type':h['health'].get('error_type'),'coordinator_pid':s['pid'],'retry_seconds':5}
 if not s.get('ready') or not state.get('ready') or not h.get('admissions') or abs(time.time()-h.get('epoch_seconds',0))>10:raise RuntimeError('Runtime is stopped/paused; no ready URL may be opened')
 allowed={'development','frontend-development','backend-development'}if p.get('http_mode')=='development'else{'optimized'}
 if state['mode']not in allowed:raise RuntimeError('Owned HTTP engine mode mismatch')
 return {'status':'RUNNING','ready':True,'scope':'MAIN_LOCAL_DEV_DEMO','mode':state['mode'],'database':h['health']['database'],'ports':{'backend':p['ports']['backend']}if dev else p['ports'],'coordinator_pid':s['pid'],'redis':h['health']['counts'],'warnings':h['health']['warnings'],**({'development_reload':reload}if dev else{})}

def supervise(p):
 validate(p);identity(p);c=Path(p['control']);mem=None;job=None;http_started=False;storage_verified=False
 if any(port(n) for n in engine.managed_ports(p).values()):raise RuntimeError('Port conflict; no unrelated process stopped')
 # Detect competing original writer servers/workers; never terminate them.
 for row in psrows():
  cmd=(row.get('CommandLine') or '').replace('\\','/').lower()
  if 'php' in str(row.get('ExecutablePath','')).lower() and competing_php_writer(cmd):raise RuntimeError('Competing PHP writer requires reviewed drain')
 for name in ['stop']:(c/name).unlink(missing_ok=True)
 mode='backend-development'if p.get('_backend_dev')else('frontend-development'if p.get('_frontend_dev')else p.get('http_mode','optimized'))
 write(c/'coordinator.json',{'pid':__import__('os').getpid(),'ready':False,'mode':mode})
 try:
  retained=port(p['redis_port'])
  if retained:
   from recovery import RetainedRedis
   record=read(p['redis_owner_state']);row=owner(record['pid'],p['redis_config'])
   if str(row['CreationDate'])!=record['creation_date'] or Path(row.get('ExecutablePath')or'').resolve()!=Path(p['memurai']).resolve():raise RuntimeError('Existing Redis identity mismatch; no adoption')
   mem=RetainedRedis(p,record)
   # All namespaces/epochs/ACL/AOF must already pass; do not rearm/reset them.
   # A retained process can be the survivor of a failed cold start, with old
   # run_id pins. Verify persistence before any readiness probe or adoption.
  else:
   log=(c/'memurai.log').open('ab');mem=subprocess.Popen([p['memurai'],p['redis_config']],stdout=log,stderr=log,creationflags=HIDDEN);log.close();job=MemoryJob(mem,128,kill_on_close=False)
  for _ in range(100):
   if port(p['redis_port']):break
   if mem.poll() is not None:raise RuntimeError('Owned Memurai exited during startup')
   time.sleep(.1)
  else:raise RuntimeError('Redis startup deadline')
  record=owner(mem.pid,p['redis_config']);write(p['redis_owner_state'],{'pid':mem.pid,'creation_date':str(record['CreationDate'])})
  recovered=store(p,'recover');storage_verified=True
  write(c/'recovery.json',{'verified':True,'digest':recovered['digest'],'counts':recovered['counts'],'aof':recovered['aof'],'reset':False,'time':time.time()})
  http(p,'start');http_started=True;write(c/'coordinator.json',{'pid':__import__('os').getpid(),'ready':True,'redis_pid':mem.pid,'mode':mode})
  while not (c/'stop').exists():
   try:runtime_health=health(p)
   except __import__('process_inventory').InventoryError as error:
    # HTTP supervisor independently closes admissions until its own probe passes.
    # An inventory transport hiccup must not tear down Redis or strand Apache.
    write(c/'monitor.json',{'time':time.time(),'status':'DEGRADED','ready':False,'reason':str(error),'retry_seconds':5})
    time.sleep(5);continue
   if mem.poll() is not None:raise RuntimeError('Owned Redis exited')
   if p.get('_backend_dev'):
    info=read(Path(p['runtime'])/'supervisor.json').get('development_reload',{})
    if info.get('status')in ['compiling','quiescing']:time.sleep(1);continue
   h=read(Path(p['runtime'])/'supervisor.json');write(c/'monitor.json',{'time':time.time(),'status':runtime_health['status'],'health':h.get('health',{})});time.sleep(5)
 except Exception as error:
  write(c/'failure.json',{'time':time.time(),'type':type(error).__name__,'message':str(error),'detail':'Failed closed; inspect private runtime log; no reset or force stop'})
  raise
 finally:
  # If quiescence cannot be proved, do NOT shut down Redis or force kill it.
  if http_started or (Path(p['runtime'])/'state.json').exists():http(p,'stop')
  if mem and mem.poll() is None:
   owner(mem.pid,p['redis_config'])
   # A failed recovery must NEVER bless unverified state as a checkpoint.
   if storage_verified:
    checkpoint=store(p);write(p['redis_checkpoint'],checkpoint)
   subprocess.run([p['php'],str(Path(__file__).with_name('runtime')/'main-store.php'),p['_file'],'stop'],creationflags=HIDDEN,check=True,timeout=15)
   mem.wait(timeout=20)
   if port(p['redis_port']):raise RuntimeError('Redis shutdown not verified')
  if job:job.close()
  if hasattr(mem,'close'):mem.close()
  (c/'coordinator.json').unlink(missing_ok=True)

def startup_pending(p,clear_exited=False):
 file=Path(p['control'])/'starting.json'
 if not file.exists():return None
 record=read(file);rows=psrows();row=next((x for x in rows if x['ProcessId']==record['pid']),None)
 if row and p['_file'] not in (row.get('CommandLine')or''):
  from process_identity import creation_microseconds
  if creation_microseconds(row['CreationDate'])/1e6-11644473600>file.stat().st_mtime:row=None
 if row:
  if p['_file'] not in (row.get('CommandLine')or''):raise RuntimeError('Startup reservation PID ownership mismatch; no process stopped')
  return record
 # A Ctrl+C during Popen/marker publication can leave the launching PID in the
 # marker. Inspect the exact profile's supervisors before declaring it exited.
 supervisors=[x for x in rows if p['_file'] in (x.get('CommandLine')or'') and '_supervise' in (x.get('CommandLine')or'')]
 if supervisors:return dict(record,pid=supervisors[0]['ProcessId'],phase='verified-profile-supervisor')
 if clear_exited:
  if (Path(p['control'])/'coordinator.json').exists()or(Path(p['runtime'])/'state.json').exists()or any(port(n)for n in engine.managed_ports(p).values()):raise RuntimeError('Exited startup has retained HTTP services/state; ownership review required')
  if port(p['redis_port']):
   from recovery import RetainedRedis
   redis=read(p['redis_owner_state']);current=owner(redis['pid'],p['redis_config'],rows)
   if current['CreationDate']!=redis['creation_date']:raise RuntimeError('Retained Redis PID identity changed; no process stopped')
   handle=RetainedRedis(p,redis)
   try:
    if handle.poll()is not None:raise RuntimeError('Retained Redis exited during startup recovery')
   finally:handle.close()
  file.unlink()  # Only a proved-exited startup marker, never a lock or data file.
 return None

def select_active(p,required=None):
 otherfile=Path(p['_file']).with_name('main-local-fallback-profile.json');other=read(otherfile);other['_file']=str(otherfile.resolve())
 primary=(Path(p['control'])/'coordinator.json').exists()or(Path(p['runtime'])/'state.json').exists()or bool(startup_pending(p));fallback=(Path(other['control'])/'coordinator.json').exists()or(Path(other['runtime'])/'state.json').exists()or bool(startup_pending(other))
 if primary and fallback:raise RuntimeError('Both engine states exist; ownership review required, no process stopped')
 if fallback or(not primary and required in ['frontend-development','backend-development']):p=other
 state=Path(p['runtime'])/'state.json'
 pending=startup_pending(p)
 recorded_mode=read(Path(p['control'])/'coordinator.json').get('mode')if(Path(p['control'])/'coordinator.json').exists()else None
 actual=read(state)['mode']if state.exists()else(pending.get('mode',p.get('http_mode','optimized'))if pending else(recorded_mode or(required if required in ['frontend-development','backend-development']else p.get('http_mode','optimized'))))
 if required and actual!=required:raise RuntimeError('A different runtime mode is active. Run php artisan system:stop before selecting '+required+'; no process was stopped')
 if actual=='frontend-development':p['_frontend_dev']=True
 if actual=='backend-development':p['_backend_dev']=True
 return p

def main():
 with ExitStack() as leases:return command_main(leases)

def command_main(leases):
 q=argparse.ArgumentParser();q.add_argument('action',choices=['start','stop','restart','health','status','preflight','rollback','_supervise']);q.add_argument('--profile',required=True);q.add_argument('--rollback-profile');q.add_argument('--active-profile',action='store_true');q.add_argument('--require-mode',choices=['optimized','frontend-development','backend-development']);q.add_argument('--frontend-dev',action='store_true');q.add_argument('--backend-dev',action='store_true');q.add_argument('--no-browser',action='store_true');a=q.parse_args();p=read(a.profile);p['_file']=str(Path(a.profile).resolve());base=dict(p)
 if a.active_profile:
  if p['scope']!='main' or p.get('http_mode')!='optimized' or a.action not in ['start','stop','restart','health','status']:raise RuntimeError('Active-profile selection is only for official main operational actions')
  p=select_active(p,a.require_mode)
 if a.frontend_dev:
  if p.get('http_mode')!='development':raise RuntimeError('Frontend development requires the approved development profile')
  p['_frontend_dev']=True
 if a.backend_dev:
  if p.get('http_mode')!='development':raise RuntimeError('Backend Development requires the enrolled fallback profile')
  p['_backend_dev']=True
 c=Path(p['control']);c.mkdir(parents=True,exist_ok=True)
 if a.action=='rollback':
  if not a.rollback_profile:raise RuntimeError('Explicit owner-approved fallback profile required')
  other=read(a.rollback_profile);other['_file']=str(Path(a.rollback_profile).resolve());validate(other)
  if other.get('http_mode')!='development' or any(other[k]!=p[k] for k in ['backend','db_port','db_name','ports','source_env_path','redis_settings_path','redis_data','redis_checkpoint','business_storage_path']):raise RuntimeError('Fallback must keep patched source, actual DB and current Redis persistence')
  if any(other[k]==p[k] for k in ['runtime','control','session_cookie']):raise RuntimeError('Fallback needs isolated runtime/control/cookie')
  with command_lock(Path(p['_file']).parent/'main-local-family.command.lock',action='main rollback'):
   # Both engines serialize storage transitions through the same family lease.
   statefile=c/'coordinator.json'
   if statefile.exists():
    state=read(statefile);owner(state['pid'],p['_file']);(c/'stop').write_text('approved runtime-only rollback drain');end=time.monotonic()+60
    while statefile.exists() and time.monotonic()<end:time.sleep(.2)
    if statefile.exists():raise RuntimeError('Rollback drain incomplete; no forced stop')
   elif (Path(p['runtime'])/'state.json').exists():raise RuntimeError('HTTP state needs ownership review before rollback')
  # Release before child start: it acquires this same family lease itself.
  args=[sys.executable,str(Path(__file__).resolve()),'start','--profile',other['_file']]
  if a.no_browser:args+=['--no-browser']
  subprocess.run(args,creationflags=HIDDEN,check=True)
  return
 if a.action in ['health','status']:
  if a.action=='status' and (c/'coordinator.json').exists():
   coordinator=read(c/'coordinator.json')
   if not coordinator.get('ready'):
    owner(coordinator['pid'],p['_file']);print(json.dumps({'status':'STARTING','ready':False,'coordinator_pid':coordinator['pid'],'ports':p['ports']}));return
  if a.action=='status' and not (c/'coordinator.json').exists():
   pending=startup_pending(p)
   if pending:print(json.dumps({'status':'STARTING','ready':False,'startup_pid':pending['pid'],'ports':p['ports']}));return
  if a.action=='status' and not (c/'coordinator.json').exists() and not(Path(p['runtime'])/'state.json').exists():
   from dev_components import inventory
   fronts=inventory();owned_ports={x['port']for x in fronts}
   if any(port(n)for n in [*p['ports'].values(),p['redis_port']]if n not in owned_ports):raise RuntimeError('Unowned port is occupied; ownership review required')
   print(json.dumps({'status':'FRONTEND_ONLY'if fronts else'STOPPED','scope':'MAIN_LOCAL_DEV_DEMO','backend_ready':False,'frontends':fronts,'ports':p['ports'],'ready':False}));return
  print(json.dumps(health(p)));return
 if a.action=='preflight':validate(p);print(json.dumps({'pass':True,'database':identity(p),'no_process_started':True}));return
 if a.action=='_supervise':supervise(p);return
 lease=leases.enter_context(command_lock(Path(p['_file']).parent/'main-local-family.command.lock',action='main '+a.action))
 if a.active_profile:
  p=select_active(base,a.require_mode);c=Path(p['control']);c.mkdir(parents=True,exist_ok=True)
  if a.frontend_dev:p['_frontend_dev']=True
 if p.get('_backend_dev'):
  from recovery import recover_backend
  if a.action in ['start','restart']:validate(p)
  recover_backend(p)
 pending=startup_pending(p,clear_exited=True)
 already_ready=(c/'coordinator.json').exists()and read(c/'coordinator.json').get('ready')
 if pending and not already_ready:
  if a.action!='start':raise RuntimeError('Owned startup still active; no stop/restart during initialization. Inspect system:status')
  lease.close();end=time.monotonic()+130
  while time.monotonic()<end:
   try:
    result=health(p)
    if result['status']=='RUNNING':print(json.dumps(result));return
    time.sleep(.2)
   except (RuntimeError,FileNotFoundError):time.sleep(.2)
  raise RuntimeError('Owned startup still not ready; no duplicate launched')
 if a.action in ['stop','restart']:
  if (c/'coordinator.json').exists():
   state=read(c/'coordinator.json');owner(state['pid'],p['_file']);(c/'stop').write_text('owner requested '+a.action+' drain; command PID '+str(os.getpid())+' at '+str(time.time()))
   end=time.monotonic()+60
   while (c/'coordinator.json').exists() and time.monotonic()<end:
    if p.get('_backend_dev')and not any(row['ProcessId']==state['pid']for row in psrows()):
     from recovery import recover_backend
     recover_backend(p);break
    time.sleep(.2)
   if (c/'coordinator.json').exists():raise RuntimeError('Drain incomplete; no force stop. Inspect logs before another action')
   reservation=c/'starting.json'
   if reservation.exists():
    if read(reservation)['pid']!=state['pid']:raise RuntimeError('Startup marker identity differs from stopped coordinator; inspect ownership')
    reservation.unlink()
  elif (Path(p['runtime'])/'state.json').exists():raise RuntimeError('HTTP state without coordinator; ownership review required')
  if a.action=='stop':print('Owned main/local stopped or already stopped; MySQL3310 and external tasks preserved');return
 validate(p)
 if not p.get('_backend_dev'):
  from dev_components import refuse_optimized
  refuse_optimized()
 if (c/'coordinator.json').exists():print(json.dumps(health(p)))
 else:
  command=[sys.executable,str(Path(__file__).resolve()),'_supervise','--profile',p['_file']]
  if p.get('_frontend_dev'):command+=['--frontend-dev']
  if p.get('_backend_dev'):command+=['--backend-dev']
  # Reserve before spawning: interruption must not expose a no-state window in
  # which another CLI can launch a second storage/coordinator family.
  mode='backend-development'if p.get('_backend_dev')else('frontend-development'if p.get('_frontend_dev')else p.get('http_mode','optimized'))
  reservation=c/'starting.json';write(reservation,{'pid':os.getpid(),'time':time.time(),'phase':'launching','mode':mode})
  launched_at=time.time()
  try:
   with (c/'coordinator.log').open('ab') as log:proc=subprocess.Popen(command,stdout=log,stderr=log,creationflags=HIDDEN)
  except BaseException:reservation.unlink(missing_ok=True);raise
  write(reservation,{'pid':proc.pid,'time':time.time(),'phase':'supervising','mode':mode})
  # Reservation, not a long-held lock, excludes duplicate startup. Independent
  # Vite terminals can now reserve their own ports while backend initializes.
  lease.close()
  # HTTP child has an85s budget, plus coordinator validation/storage recovery.
  # The old65s parent deadline could report failure before its child finished.
  end=time.monotonic()+130
  while time.monotonic()<end:
   if proc.poll() is not None:
    reservation.unlink(missing_ok=True)
    evidence=c/'store-error.json'
    if evidence.exists() and evidence.stat().st_mtime>=launched_at and (c/'failure.json').exists() and read(c/'failure.json').get('time',0)>=launched_at:
     error=read(evidence);raise RuntimeError('Startup failed at Redis '+error.get('mode','verification')+': '+error.get('message','verification failed')+'; evidence: '+str(evidence))
    raise RuntimeError('Startup refused/failed; inspect '+str(c/'failure.json')+' and '+str(c/'coordinator.log'))
   try:
    result=health(p)
    if result['status']=='RUNNING':print(json.dumps(result));reservation.unlink(missing_ok=True);break
    time.sleep(.2)
   except (FileNotFoundError,RuntimeError):time.sleep(.2)
  else:raise RuntimeError('Startup deadline; inspect ownership, never launch duplicate process')
 if not a.no_browser:
  if p.get('_backend_dev'):webbrowser.open('http://127.0.0.1:'+str(p['ports']['backend']))
  else:
   for key in ['admin','customer']:webbrowser.open('http://127.0.0.1:'+str(p['ports'][key]))

if __name__=='__main__':
 try:main()
 except KeyboardInterrupt:print('Runtime command cancelled; no forced stop. Inspect system:status for an owned startup before retry.',file=sys.stderr);sys.exit(130)
 except Exception as error:print('MAIN LOCAL NOT ACTIVATED/NOT READY: '+str(error),file=sys.stderr);sys.exit(1)
