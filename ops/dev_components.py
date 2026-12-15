"""One-shot ownership claims for terminal-owned Vite. No frontend supervisor."""
from pathlib import Path
import argparse,json,os,time,sys,uuid,socket
from contextlib import ExitStack
from native_local import read,write,psrows,command_lock
import dev_policy
ROOT=dev_policy.ROOT;STATE=dev_policy.PRIVATE/'dev-components';PORTS={'admin':5174,'customer':5173}
QA=None
if os.environ.get('VTO_DEV_QA_PROFILE'):
 f=Path(os.environ['VTO_DEV_QA_PROFILE']).resolve()
 if not f.is_relative_to(ROOT/'.codex-artifacts'):raise RuntimeError('QA frontend profile isolation')
 QA=read(f)|{'_file':str(f)}
 if QA['scope']!='qa'or QA['db_port']!=3311 or QA['redis_port']!=6382 or QA['ports']!={'backend':8256,'admin':8284,'customer':8283}:raise RuntimeError('QA frontend identity')
 STATE=Path(QA['runtime']).parent/'dev-components';PORTS={k:QA['ports'][k]for k in ['admin','customer']}
def listening(port):
 with socket.socket()as s:return s.connect_ex(('127.0.0.1',port))==0
def live(record,rows):
 p=next((x for x in rows if x['ProcessId']==record['pid']),None)
 if not p:return False
 if str(p['CreationDate'])!=record['created']:return False
 command=(p.get('CommandLine')or'').replace('\\','/').lower()
 if 'node.exe'not in(p.get('ExecutablePath')or'').lower()or'ops/runtime-cli.mjs'not in command or('dev '+record['component'])not in command:raise RuntimeError('Vite ownership mismatch; no process stopped')
 return True
def inventory(clean=False):
 STATE.mkdir(exist_ok=True);rows=psrows();out=[]
 for name in PORTS:
  f=STATE/(name+'.json')
  if not f.exists():continue
  item=read(f)
  if live(item,rows):out.append(item)
  elif listening(item['port']):raise RuntimeError('Stale Vite claim has occupied port; inspect ownership')
  elif clean:f.unlink();(STATE/(name+'.stop')).unlink(missing_ok=True)
 return out
def refuse_optimized():
 if inventory(clean=True):raise RuntimeError('Independent Development Vite is running. Stop each terminal with Ctrl+C or npm run dev:stop before Optimized; no process stopped')
def main():
 q=argparse.ArgumentParser();q.add_argument('action',choices=['reserve','release','stop','status']);q.add_argument('component',choices=PORTS);q.add_argument('--pid',type=int);a=q.parse_args();STATE.mkdir(exist_ok=True)
 file=STATE/(a.component+'.json');stop=STATE/(a.component+'.stop')
 if a.action=='status':print(json.dumps(inventory()));return
 with ExitStack()as leases:
  # Only a new reservation competes with a mode switch. Stopping/releasing an
  # existing terminal must not wait behind a backend drain/restart.
  if a.action=='reserve':leases.enter_context(command_lock(dev_policy.PRIVATE/'main-local-family.command.lock',action='Vite reserve '+a.component))
  leases.enter_context(command_lock(STATE/(a.component+'.command.lock'),action='Vite '+a.action+' '+a.component))
  rows=psrows();items=inventory(clean=True)
  if a.action=='reserve':
   dev_policy.check(a.component,QA)
   for filename in ([]if QA else['main-local-profile.json','main-local-fallback-profile.json']):
    p=read(dev_policy.PRIVATE/filename);v=Path(p['runtime']);c=Path(p['control'])
    for marker in [v/'state.json',c/'starting.json']:
     if marker.exists():
      mode=read(marker).get('mode',p.get('http_mode','optimized'))
      if mode!='backend-development':raise RuntimeError('Stop coupled '+mode+' runtime before starting independent Vite')
   if any(x['component']==a.component for x in items)or listening(PORTS[a.component]):raise RuntimeError('Frontend port already owned/occupied; no duplicate Vite started')
   row=next((x for x in rows if x['ProcessId']==a.pid),None)
   if not row:raise RuntimeError('Frontend caller identity missing')
   record={'pid':a.pid,'created':str(row['CreationDate']),'component':a.component,'port':PORTS[a.component],'mode':'independent-development','token':uuid.uuid4().hex};live(record,rows);stop.unlink(missing_ok=True);write(file,record);print(json.dumps({'claim':record,'stop_file':str(stop),'backend_port':QA['ports']['backend'] if QA else 8000,'admin_port':PORTS['admin']}));return
  item=next((x for x in items if x['component']==a.component),None)
  if not item:print('Frontend already stopped; nothing terminated');return
  if a.action=='release':
   if a.pid!=item['pid']:raise RuntimeError('Only the exact Vite process can release its claim')
   file.unlink();stop.unlink(missing_ok=True);return
  stop.write_text(item['token']);print('Graceful stop requested for owned '+a.component,flush=True)
 # Do not hold the family lock while the terminal process closes/releases.
 end=time.monotonic()+25
 while file.exists()and time.monotonic()<end:time.sleep(.2)
 if file.exists():raise RuntimeError('Vite did not acknowledge graceful stop; no forced termination')
 print('Frontend stopped; other frontend/backend were not stopped')
if __name__=='__main__':
 try:main()
 except Exception as e:print(str(e),file=sys.stderr);sys.exit(1)
