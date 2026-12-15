"""Owned loopback runtimes. No installation, credential output, DB migration or Redis reset."""
from pathlib import Path
import argparse,subprocess,json,os,sys,time,socket,hashlib,urllib.request,ctypes,msvcrt,uuid,webbrowser
from win_resources import memory
from authorization import authorize,enroll,operational_fallback
from process_identity import validate_apache,stop_verified_apache,descendant_ids
from health_state import HealthState
sys.path.insert(0,str(Path(__file__).resolve().parent.parent))
# Structured subprocess pipes must not inherit a Windows ANSI code page.
for _stream in [sys.stdout,sys.stderr]:
 if hasattr(_stream,'reconfigure'):_stream.reconfigure(encoding='utf-8',errors='strict')
os.environ['PYTHONIOENCODING']='utf-8:strict'
HIDDEN=0x08000000

def managed_ports(p):
 return {'backend':p['ports']['backend']}if p.get('_backend_dev')else p['ports']

def compile_command(p):
 args=[p['php'],Path(__file__).with_name('compile.php'),p['_file']]
 if p.get('_backend_dev'):args+=['--development-backend']
 return args
def write(path,value):
 path=Path(path);temp=path.with_name(path.name+'.'+uuid.uuid4().hex+'.tmp');temp.write_text(json.dumps(value,indent=2),encoding='utf-8')
 deadline=time.monotonic()+1.5;retries=0
 try:
  while True:
   try:os.replace(temp,path);return retries
   except OSError as error:
    if getattr(error,'winerror',None) not in (5,32,33) or time.monotonic()>=deadline:raise
    retries+=1;time.sleep(.02)
 finally:
  if temp.exists():temp.unlink()
def run(args,**kw):return subprocess.run([str(x)for x in args],creationflags=HIDDEN,check=True,**kw)
def output(args,**kw):return subprocess.check_output([str(x)for x in args],creationflags=HIDDEN,text=True,encoding='utf-8',errors='strict',**kw)
def listening(port):
 with socket.socket()as s:return s.connect_ex(('127.0.0.1',int(port)))==0
def sha(path):return hashlib.sha256(Path(path).read_bytes()).hexdigest()
def processes():
 from process_inventory import processes as inventory
 return inventory()
def owned(pid,command_marker):
 p=next((p for p in processes()if p['ProcessId']==pid),None)
 if not p or command_marker not in (p['CommandLine']or''):raise RuntimeError('Process ownership mismatch; no process terminated')
 return p
def check(p):
 try:data=json.loads(output([p['php'],Path(__file__).with_name('probe.php'),p['_file']],timeout=8))
 except subprocess.TimeoutExpired as error:
  progress=Path(p['runtime'])/'probe-progress.json'
  stage=json.loads(progress.read_text(encoding='utf-8')).get('stage')if progress.exists()else'php_startup'
  raise RuntimeError('Readiness probe exceeded 8s at '+str(stage)+'; admissions closed; inspect '+str(progress))from error
 if not data.get('pass'):raise RuntimeError('DB/Redis/config health gate failed')
 redis_pid=p['redis_pid']
 if p['scope']=='main' and p.get('redis_owner_state'):
  # PID is mutable operational state, never part of the owner-pinned profile.
  rs=json.loads(Path(p['redis_owner_state']).read_text(encoding='utf-8'))
  record=owned(rs['pid'],p['redis_config'])
  if str(record.get('CreationDate'))!=rs['creation_date']:raise RuntimeError('Redis process identity changed')
  redis_pid=rs['pid']
 metrics=memory(redis_pid)
 if max(metrics['peak'],metrics['private_commit'])>=128*1024**2:raise RuntimeError('Redis process resource safety boundary128MiB')
 disk=sum(f.stat().st_size for f in Path(p['redis_data']).rglob('*')if f.is_file())
 if disk>=900*1024**2:raise RuntimeError('Redis retained disk safety boundary900MiB')
 data.update(redis_process_memory=metrics,redis_retained_disk_bytes=disk)
 return data
def main_gates(p):
 if p['scope']=='qa':
  if p['db_port']!=3311 or p['db_name']!='logistics_system_test' or p['db_user']!='viettrung_qa_runner':raise RuntimeError('QA DB allowlist gate')
  if set(p['ports'].values()) & {8000,5173,5174,8156,8183,8184}:raise RuntimeError('QA cannot use operating/read-profile ports')
  if not Path(p['runtime']).resolve().is_relative_to(Path(__file__).resolve().parents[2]/'.codex-artifacts'):raise RuntimeError('QA runtime files must remain isolated from operating storage')
  if p.get('business_storage_path')and not Path(p['business_storage_path']).resolve().is_relative_to(Path(__file__).resolve().parents[2]/'.codex-artifacts'):raise RuntimeError('QA payload files must remain isolated')
 elif p['scope']=='main':
  # The launcher does not manufacture approvals or mark gates PASS.
  approval=authorize(p)
  required=['security','redis_license','redis_capacity','quota_policy','schema','callbacks','backup_restore','single_writer_inventory','session_transition','business_uat_scope','storage_preservation','candidate_manifest']
  for key in required:
   row=approval.get('gates',{}).get(key,{})
   if row.get('status')!='PASS' or not Path(row.get('evidence','')).is_file() or sha(row['evidence'])!=row.get('sha256'):raise RuntimeError('Main release gate missing: '+key)
  manifest=json.loads(Path(approval['gates']['candidate_manifest']['evidence']).read_text(encoding='utf-8-sig'))
  if p.get('_backend_dev'):
   if p.get('http_mode')!='development':raise RuntimeError('Backend Development requires the exact enrolled fallback profile')
   import dev_policy;dev_policy.check('backend',p);dev_policy.syntax(p)
  for group in ([]if p.get('_backend_dev')else manifest.get('roots',[])):
   base=Path(group['root']).resolve()
   if group.get('exact_tree'):
    expected={item['path'] for item in group['files']}
    actual={x.relative_to(base).as_posix() for x in base.rglob('*') if x.is_file()}
    if actual!=expected:raise RuntimeError('Approved candidate file inventory changed')
   for item in group['files']:
    file=(base/item['path']).resolve()
    if not file.is_relative_to(base)or not file.is_file()or sha(file)!=item['sha256']:raise RuntimeError('Approved candidate/build/runtime manifest mismatch')
  if not manifest.get('roots'):raise RuntimeError('Empty candidate manifest cannot authorize main')
  if p['db_port']!=3310 or p['ports']!={'backend':8000,'admin':5174,'customer':5173}:raise RuntimeError('Main identity mapping mismatch')
 else:raise RuntimeError('Unknown runtime scope')
 if p.get('_backend_dev')and p['scope']=='qa':
  import dev_policy;dev_policy.check('backend',p);dev_policy.syntax(p)
 if p.get('bind')!='127.0.0.1':raise RuntimeError('Loopback binding required')
 if p.get('queue')!='sync' or p.get('scheduler_owner')!='external-preserved':raise RuntimeError('Queue/scheduler ownership requires a separately reviewed profile')
def lock(path):
 f=Path(path).open('a+b');f.seek(0)
 try:msvcrt.locking(f.fileno(),msvcrt.LK_NBLCK,1)
 except OSError:f.close();raise RuntimeError('Another runtime owns the database writer lease')
 return f
def start(p,development=False,no_browser=False,frontend_dev=False,backend_dev=False):
 if backend_dev:p['_backend_dev']=True
 development=development or frontend_dev
 mode='backend-development'if backend_dev else('frontend-development'if frontend_dev else('development'if development else'optimized'))
 main_gates(p);v=Path(p['runtime']);v.mkdir(parents=True,exist_ok=True)
 if (v/'state.json').exists():
  s=json.loads((v/'state.json').read_text())
  try:owned(s['supervisor_pid'],p['_file'])
  except RuntimeError:raise RuntimeError('Stale runtime state: inspect ownership and drain before recovery')
  if not s.get('ready'):raise RuntimeError('Owned runtime is starting or paused; inspect health before another action')
  if s.get('mode')!=mode:raise RuntimeError('A different owned mode is running; drain/stop it before switching mode')
  print('Already running; no duplicate processes started');return
 if any(listening(port)for port in managed_ports(p).values()):raise RuntimeError('Port occupied; no unrelated process stopped')
 # Validate the DB/Redis identity before starting an Apache or Vite process.
 run(compile_command(p),stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 check(p)
 args=[sys.executable,str(Path(__file__).resolve()),'_supervise','--profile',p['_file']]
 if development:args+=['--development']
 if frontend_dev:args+=['--frontend-development']
 if backend_dev:args+=['--backend-development']
 log=(v/'supervisor.log').open('ab');proc=subprocess.Popen(args,stdout=log,stderr=log,creationflags=HIDDEN);log.close()
 deadline=time.monotonic()+45
 while time.monotonic()<deadline:
  if proc.poll()is not None:raise RuntimeError('Supervisor startup failed; inspect private log')
  if(v/'state.json').exists():
   state=json.loads((v/'state.json').read_text())
   if state.get('ready'):
    print(json.dumps({'status':'RUNNING','scope':p['scope'],'mode':state['mode'],'ports':p['ports'],'processes':state['processes'],'supervisor_pid':proc.pid}))
    if not no_browser:
     for key in ['admin','customer']:webbrowser.open('http://127.0.0.1:'+str(p['ports'][key]))
    return
  time.sleep(.2)
 raise RuntimeError('Startup deadline exceeded; inspect supervisor state before retry')
def stop(p):
 v=Path(p['runtime']);f=v/'state.json'
 if not f.exists():print('Runtime has no owned running state; no process stopped');return
 s=json.loads(f.read_text());owned(s['supervisor_pid'],p['_file']);(v/'pause').write_text('owner stop');(v/'stop').write_text('drain then stop')
 deadline=time.monotonic()+65
 while f.exists()and time.monotonic()<deadline:time.sleep(.2)
 if f.exists():raise RuntimeError('Drain incomplete; process left running with admissions closed. No forced kill')
 print('Owned runtime drained/stopped; MySQL, Redis state and external tasks preserved')
def build(p):
 v=Path(p['runtime'])
 if(v/'state.json').exists():raise RuntimeError('Stop this owned runtime before publishing a new paired frontend release')
 root=Path(p['release_root']);root.mkdir(parents=True,exist_ok=True);release=root/('build-'+time.strftime('%Y%m%d-%H%M%S')+'-'+uuid.uuid4().hex[:8]);release.mkdir()
 # Build into a new release directory. Existing active release remains intact on either failure.
 for kind in ['admin','customer']:
  source=Path(p[kind+'_source']);env=os.environ.copy();env.update({'VITE_API_BASE_URL':'http://127.0.0.1:'+str(p['ports']['admin']),'VITE_CUSTOMER_API_URL':''})
  with(release/(kind+'-build.log')).open('wb')as log:run(['C:/Program Files/nodejs/node.exe','C:/Program Files/nodejs/node_modules/npm/bin/npm-cli.js','run','build','--','--outDir',str(release/kind)],cwd=source,env=env,stdout=log,stderr=log)
  if not(release/kind/'index.html').is_file():raise RuntimeError('Missing frontend entry after build')
 write(root/'active-release.json',{'path':str(release),'admin_index_sha256':sha(release/'admin/index.html'),'customer_index_sha256':sha(release/'customer/index.html')})
 print('Both frontend builds verified; release pointer published atomically: '+str(release))
def supervise(p,development,frontend_dev=False,backend_dev=False):
 if backend_dev:p['_backend_dev']=True
 v=Path(p['runtime']);main_gates(p);lease_root=Path(__file__).resolve().parent/'private';lease_root.mkdir(exist_ok=True);lease=lock(lease_root/('mysql-127.0.0.1-'+str(p['db_port'])+'-'+p['db_name']+'.writer.lock'));children=[];apache=None;artisan=None;ps=[]
 reload=None
 for name in ['pause','stop']:
  if(v/name).exists():(v/name).unlink()
 (v/'active').mkdir(exist_ok=True)
 if list((v/'active').glob('*.json')):raise RuntimeError('Stale active request markers require ownership inspection; no automatic cleanup')
 state={'supervisor_pid':os.getpid(),'ready':False,'mode':'backend-development'if backend_dev else('frontend-development'if frontend_dev else('development'if development else'optimized')),'ports':managed_ports(p),'processes':[]};write(v/'supervisor.json',{'admissions':False,'epoch_seconds':int(time.time())});write(v/'state.json',state)
 def record_children():
  state['processes']=[{'pid':c.pid,'owned_parent':os.getpid()}for c in children];write(v/'state.json',state)
 try:
  run(compile_command(p),stdout=subprocess.PIPE,stderr=subprocess.PIPE)
  generate_apache(p,development,frontend_dev,backend_dev)
  if not development or frontend_dev:
   run([p['apache'],'-t','-f',v/'apache.conf'],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
   apache=subprocess.Popen([p['apache'],'-f',str(v/'apache.conf')],creationflags=HIDDEN);children.append(apache);record_children()
  if development and not frontend_dev:
   env=os.environ.copy();env['APP_CONFIG_CACHE']=os.path.relpath(v/'config.php',p['backend']).replace('\\','/');env['LARAVEL_STORAGE_PATH']=str(v/'storage');env['PHPRC']=str(v)
   log=(v/'development-backend.log').open('ab');artisan=subprocess.Popen([p['php'],'artisan','serve','--host=127.0.0.1','--port='+str(p['ports']['backend']),'--tries=1','--no-reload'],cwd=p['backend'],env=env,stdout=log,stderr=log,creationflags=HIDDEN);children.append(artisan);log.close();record_children()
  if development:
   # Invoke Vite directly: npm run dev is now a coordinator adapter, not a server.
   for kind in ['admin','customer']:
    frontend_env=os.environ.copy();frontend_env.update({'VITE_API_BASE_URL':'http://127.0.0.1:'+str(p['ports']['admin']),'VITE_CUSTOMER_API_URL':''})
    log=(v/('development-'+kind+'.log')).open('ab');children.append(subprocess.Popen(['C:/Program Files/nodejs/node.exe',str(Path(p[kind+'_source'])/'node_modules/vite/bin/vite.js'),'--config',str(v/(kind+'-vite.mjs'))],cwd=p[kind+'_source'],env=frontend_env,stdout=log,stderr=log,creationflags=HIDDEN));log.close();record_children()
  deadline=time.monotonic()+30
  while not all(listening(x)for x in managed_ports(p).values()):
   if any(c.poll()is not None for c in children)or time.monotonic()>deadline:raise RuntimeError('Owned child failed startup')
   time.sleep(.1)
  latest=check(p);write(v/'supervisor.json',{'admissions':True,'epoch_seconds':int(time.time()),'health':latest,'supervisor_pid':os.getpid()})
  if not development or frontend_dev:
   with urllib.request.urlopen('http://127.0.0.1:'+str(p['ports']['backend'])+'/__runtime_health/',timeout=5)as response:health=json.load(response)
   if not health.get('opcache')or health.get('sapi')!='apache2handler'or not health.get('zts'):raise RuntimeError('Native Apache/OPcache health failed')
  ps=processes();family=descendant_ids(ps,{c.pid for c in children})
  state['processes']=[{'pid':x['ProcessId'],'name':x['Name'],'parent':x['ParentProcessId']}for x in ps if x['ProcessId']in family];enroll(p);state['ready']=True;write(v/'state.json',state)
  if backend_dev:
   from dev_reload import BackendReload
   reload=BackendReload(p)
  last_health=0;probe_state=HealthState();latest={};paused=False;decision_recorded=False;reasons=[]
  while True:
   if any(c.poll()is not None for c in children):paused=True;reasons.append('owned_child_exit')
   if time.monotonic()-last_health>=5 and not(reload and reload.info.get('status')in ['compiling','quiescing']):
    latest=probe_state.verify(lambda:check(p))
    if not probe_state.ok:write(v/'health-failure.json',dict(latest,time=time.time(),retry_seconds=5,admissions=False))
    last_health=time.monotonic()
   if(v/'pause').exists():paused=True;reasons.append('explicit_pause_request')
   if(v/'stop').exists():paused=True;reasons.append('explicit_stop_request')
   before=reload.info.get('status')if reload else None
   dev=reload.poll()if reload and not paused else None
   if dev and before!='ready'and dev['status']=='ready':
    latest=probe_state.verify(lambda:check(p));last_health=time.monotonic()
   app_ready=not paused and probe_state.ok and(not dev or dev['status']=='ready')
   write(v/'supervisor.json',{'admissions':app_ready,'epoch_seconds':int(time.time()),'health':latest,'supervisor_pid':os.getpid(),**({'development_reload':dev}if dev else{})})
   if reload and state['ready']!=app_ready:state['ready']=app_ready;write(v/'state.json',state)
   if paused:
    if not decision_recorded:
     write(v/'stop-decision.json',{'time':time.time(),'supervisor_pid':os.getpid(),'reasons':sorted(set(reasons)),'child_exit_codes':[c.poll()for c in children],'health':latest,'active_requests':len(list((v/'active').glob('*.json'))),'automatic_reset':False});decision_recorded=True
    state['ready']=False;state['child_exit_codes']=[c.poll()for c in children];state['last_health']=latest;write(v/'state.json',state)
    # Once paused, never automatically resume. Wait for every admitted request to finish.
    if not list((v/'active').glob('*.json')):break
   time.sleep(.2)
 except Exception as error:
  detail={'type':type(error).__name__,'message':str(error)}
  if isinstance(error,subprocess.CalledProcessError):detail['private_stderr']=(error.stderr or b'').decode(errors='replace')if isinstance(error.stderr,bytes)else error.stderr
  write(v/'startup-error.json',detail);raise
 finally:
  write(v/'supervisor.json',{'admissions':False,'epoch_seconds':int(time.time())})
  if reload:reload.close()
  if list((v/'active').glob('*.json')):raise RuntimeError('Active requests remain: refusing to stop children')
  if apache:
   marker=str(v/'apache.conf');snapshot=processes();parent=next((x for x in snapshot if x['ProcessId']==apache.pid),None)
   apache_children=[x for x in snapshot if x['ParentProcessId']==apache.pid and x['Name']=='httpd.exe']
   if parent:validate_apache(parent,p['apache'],marker)
   for record in apache_children:validate_apache(record,p['apache'],marker)
   # A non-service Windows Apache has no SCM shutdown endpoint. Once the PHP
   # admission guard is closed and quiescent, stop the verified parent/worker pair.
   stops=[]
   if parent:stops.append({'pid':parent['ProcessId'],'result':stop_verified_apache(parent,p['apache'],marker,processes)})
   elif apache.poll()is None:raise RuntimeError('Apache parent identity unavailable; no termination')
   apache.wait(timeout=30)
   for record in apache_children:stops.append({'pid':record['ProcessId'],'result':stop_verified_apache(record,p['apache'],marker,processes)})
   write(v/'apache-cleanup.json',{'quiescent':True,'stops':stops})
   pidfile=v/'apache.pid'
   if pidfile.exists():
    if pidfile.read_text().strip()!=str(apache.pid):raise RuntimeError('Apache PID file mismatch; no removal')
    pidfile.unlink()
  # Artisan owns its PHP built-in server child. Stop only that verified descendant
  # after the same admission gate has reached quiescence.
  if development and artisan:
   snapshot=processes();family={artisan.pid};descendants=[]
   for _ in range(8):
    found=[x for x in snapshot if x['ParentProcessId']in family and x['ProcessId']not in family]
    if not found:break
    descendants+=found;family.update(x['ProcessId']for x in found)
   for record in reversed(descendants):
    if record['Name']=='conhost.exe':continue
    marker='127.0.0.1:'+str(p['ports']['backend'])
    if record['Name']not in ['php.exe','cmd.exe']or marker not in(record['CommandLine']or'')or'server.php'not in(record['CommandLine']or''):raise RuntimeError('Unexpected artisan descendant; no termination')
    if any(x['ProcessId']==record['ProcessId']for x in processes()):
     current=owned(record['ProcessId'],marker)
     if current['CreationDate']!=record['CreationDate']:raise RuntimeError('Artisan descendant PID reused; no termination')
     subprocess.run(['C:/Program Files/PowerShell/7/pwsh.exe','-NoProfile','-Command','Stop-Process -Id '+str(record['ProcessId'])+' -ErrorAction SilentlyContinue'],creationflags=HIDDEN,capture_output=True)
     if any(x['ProcessId']==record['ProcessId']for x in processes()):raise RuntimeError('Owned artisan descendant still running')
  for child in children:
   if child is apache or child.poll()is not None:continue
   record=owned(child.pid,'artisan'if child is artisan else str(v));child.terminate();child.wait(timeout=15)
  deadline=time.monotonic()+5
  while any(listening(port)for port in managed_ports(p).values())and time.monotonic()<deadline:time.sleep(.1)
  if any(listening(port)for port in managed_ports(p).values()):raise RuntimeError('Profile ports still occupied after owned cleanup; stop not accepted')
  if(v/'state.json').exists():(v/'state.json').unlink()
  write(v/'last-stop.json',{'time':time.time(),'drained':True,'processes':state['processes'],'child_exit_codes':state.get('child_exit_codes'),'last_health':state.get('last_health')});lease.close()
def generate_apache(p,development,frontend_dev=False,backend_dev=False):
 if backend_dev:development=True
 v=Path(p['runtime']);php=Path(p['php']).parent;ar=Path(p['apache']).parents[1];b=Path(p['backend']);ports=p['ports'];root=Path(__file__).resolve().parent
 public=v/'public';public.mkdir(exist_ok=True);(public/'index.php').write_text('<?php require '+json.dumps((b/'public/index.php').as_posix())+';')
 # Preserve public source assets in the profile, without modifying source public/.
 import shutil
 for source in(b/'public').iterdir():
  if source.name in ['index.php','storage']or source.is_symlink():continue
  if source.is_file():shutil.copy2(source,public/source.name)
 payload=Path(p.get('business_storage_path',v/'storage/app'));destination=payload/'public';destination.mkdir(parents=True,exist_ok=True);link=public/'storage'
 if link.exists():
  if link.resolve()!=destination.resolve():raise RuntimeError('Existing profile storage link has a different owner/target')
 else:run(['cmd.exe','/d','/c','mklink','/J',link,destination],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
 ini=(php/'php.ini').read_text(encoding='utf-8-sig')+'\nextension_dir="'+(php/'ext').as_posix()+'"\nzend_extension="'+(php/'ext/php_opcache.dll').as_posix()+'"\nopcache.enable=1\nopcache.memory_consumption=192\nopcache.validate_timestamps='+('0'if p['scope']=='main'and not backend_dev else'1')+'\nopcache.revalidate_freq=0\nauto_prepend_file="'+(v/'guard.php').as_posix()+'"\n'
 (v/'php.ini').write_text(ini);(v/'guard.php').write_text('<?php $runtime='+json.dumps(v.as_posix())+'; require '+json.dumps((root/'guard.php').as_posix())+';')
 mods=['authz_core','authz_host','dir','mime','rewrite','env','setenvif','alias','proxy','proxy_http','headers']
 listen=[ports['backend']]if not development or frontend_dev or backend_dev else[ports['backend']+1]
 if not development:listen+= [ports['admin'],ports['customer']]
 conf='ServerRoot "'+ar.as_posix()+'"\nServerName localhost\n'+''.join('Listen 127.0.0.1:'+str(x)+'\n'for x in listen)+''.join(f'LoadModule {m}_module modules/mod_{m}.so\n'for m in mods)+f'LoadModule php_module "{(php/"php8apache2_4.dll").as_posix()}"\nPHPIniDir "{v.as_posix()}"\nThreadsPerChild 16\nThreadStackSize 8388608\nTimeout 30\nTypesConfig conf/mime.types\nPidFile "{v.as_posix()}/apache.pid"\nErrorLog "{v.as_posix()}/apache.log"\nSetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1\n'
 conf+=f'<VirtualHost 127.0.0.1:{listen[0]}>\nDocumentRoot "{public.as_posix()}"\nSetEnv APP_ENV '+('production'if p['scope']=='main'else'testing')+f'\nSetEnv LARAVEL_STORAGE_PATH "{v.as_posix()}/storage"\n'
 for key in ['CONFIG','SERVICES','PACKAGES','EVENTS']:conf+=f'SetEnv APP_{key}_CACHE "'+os.path.relpath(v/(key.lower()+'.php'),b).replace('\\','/')+'"\n'
 healthdir=v/'health';healthdir.mkdir(exist_ok=True);(healthdir/'index.php').write_text('<?php header("Content-Type: application/json"); echo json_encode(["sapi"=>PHP_SAPI,"zts"=>PHP_ZTS,"opcache"=>(bool)(opcache_get_status(false)["opcache_enabled"]??false),"supervisor"=>json_decode(file_get_contents('+json.dumps((v/'supervisor.json').as_posix())+'),true)]);')
 conf+=f'Alias /__runtime_health/ "{healthdir.as_posix()}/"\nAlias /storage/ "{destination.as_posix()}/"\n<Directory "{destination.as_posix()}">\nRequire local\nOptions -Indexes\n<FilesMatch "\\.(php|phtml|phar)$">\nRequire all denied\n</FilesMatch>\n</Directory>\n<Directory "{healthdir.as_posix()}">\nRequire local\nDirectoryIndex index.php\n<FilesMatch "\\.php$">\nSetHandler application/x-httpd-php\n</FilesMatch>\n</Directory>\n<Directory "{public.as_posix()}">\nRequire local\nAllowOverride All\nOptions FollowSymLinks\nDirectoryIndex index.php\n<FilesMatch "\\.php$">\nSetHandler application/x-httpd-php\n</FilesMatch>\n</Directory>\n</VirtualHost>\n'
 if not development:
  release=Path(json.loads((Path(p['release_root'])/'active-release.json').read_text())['path'])
  for kind in ['admin','customer']:
   dist=release/kind;conf+=f'<VirtualHost 127.0.0.1:{ports[kind]}>\nDocumentRoot "{dist.as_posix()}"\nProxyRequests Off\nProxyPreserveHost On\n'
   # Chat has a90s orchestration budget (bounded provider retries/tools). Define
   # these longer workers BEFORE the generic portal worker to avoid Apache
   # worker sharing silently inheriting its30s timeout. Browser deadline is150s.
   for path in ['customer-portal/chat/messages','customer-portal/public-chat/messages']:
    conf+=f'ProxyPass /{path} http://127.0.0.1:{ports["backend"]}/{path} connectiontimeout=5 timeout=120 retry=0\nProxyPassReverse /{path} http://127.0.0.1:{ports["backend"]}/{path}\n'
   for path in ['graphql','customer-auth/','customer-portal/','sanctum/','api/','storage/']:conf+=f'ProxyPass /{path} http://127.0.0.1:{ports["backend"]}/{path}\nProxyPassReverse /{path} http://127.0.0.1:{ports["backend"]}/{path}\n'
   conf+=f'<Directory "{dist.as_posix()}">\nRequire local\nDirectoryIndex index.html\nFallbackResource /index.html\n</Directory>\n</VirtualHost>\n'
 elif not backend_dev:
  for kind in ['admin','customer']:
   source=Path(p[kind+'_source']);original=source/('vite.config.ts'if kind=='admin'else'vite.config.js')
   proxy={path:{'target':'http://127.0.0.1:'+str(ports['backend']),'proxyTimeout':120000}for path in ['/customer-portal/chat/messages','/customer-portal/public-chat/messages']}
   proxy.update({path:'http://127.0.0.1:'+str(ports['backend'])for path in ['/graphql','/api','/customer-auth','/customer-portal','/sanctum','/storage']})
   # mergeConfig keeps original key insertion order. Reorder managed proxy
   # keys explicitly so a pre-existing /customer-portal rule cannot shadow chat.
   (v/(kind+'-vite.mjs')).write_text('import {loadConfigFromFile,mergeConfig,defineConfig} from '+json.dumps((source/'node_modules/vite/dist/node/index.js').as_uri())+';\nconst c=await loadConfigFromFile({command:"serve",mode:"development"},'+json.dumps(str(original))+');const managed=defineConfig({server:{host:"127.0.0.1",port:'+str(ports[kind])+',strictPort:true,proxy:'+json.dumps(proxy)+'}});const merged=mergeConfig(c.config,managed);merged.server.proxy={...managed.server.proxy,...merged.server.proxy};export default merged;')
 (v/'apache.conf').write_text(conf)
def entry():
 ap=argparse.ArgumentParser();ap.add_argument('action',choices=['start','stop','restart','health','build','development','frontend-development','backend-development','rollback','_supervise']);ap.add_argument('--profile',required=True);ap.add_argument('--rollback-profile');ap.add_argument('--no-browser',action='store_true');ap.add_argument('--development',action='store_true');ap.add_argument('--frontend-development',action='store_true');ap.add_argument('--backend-development',action='store_true');args=ap.parse_args();file=str(Path(args.profile).resolve());p=json.loads(Path(file).read_text(encoding='utf-8-sig'));p['_file']=file
 if args.action=='start':start(p,no_browser=args.no_browser)
 elif args.action=='stop':stop(p)
 elif args.action=='restart':stop(p);start(p,no_browser=args.no_browser)
 elif args.action=='development':start(p,True,args.no_browser)
 elif args.action=='frontend-development':start(p,True,args.no_browser,True)
 elif args.action=='backend-development':start(p,False,args.no_browser,False,True)
 elif args.action=='health':
  result=check(p);write(Path(p['runtime'])/'health-last.json',result);print(json.dumps(result,indent=2))
 elif args.action=='build':build(p)
 elif args.action=='_supervise':supervise(p,args.development,args.frontend_development,args.backend_development)
 elif args.action=='rollback':
  if not args.rollback_profile:raise RuntimeError('Explicit rollback profile required; no session-protection OFF fallback')
  other=json.loads(Path(args.rollback_profile).read_text(encoding='utf-8-sig'));other['_file']=str(Path(args.rollback_profile).resolve());main_gates(other)
  if other.get('session_cookie')==p.get('session_cookie')or other.get('runtime')==p.get('runtime'):raise RuntimeError('Rollback requires isolated session namespace/storage plus preserved Redis tombstones')
  run([other['php'],Path(__file__).with_name('compile.php'),other['_file']],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
  check(other);stop(p);start(other,True,args.no_browser)
if __name__=='__main__':
 try:entry()
 except Exception as e:print(type(e).__name__+': '+str(e),file=sys.stderr);sys.exit(1)
