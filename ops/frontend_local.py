"""Local-owner frontend rebuild only. No backend/vendor/env changes or DB operations."""
from pathlib import Path
import argparse,copy,datetime,getpass,hashlib,json,shutil,socket,sys
from contextlib import ExitStack
ROOT=Path(__file__).resolve().parent.parent
sys.path.insert(0,str(ROOT/'ops/runtime'))
import runtime as engine
from authorization import authorize,verified_receipt,operational_fallback
from native_local import command_lock

def read(p):return json.loads(Path(p).read_text(encoding='utf-8-sig'))
def sha(p):return hashlib.sha256(Path(p).read_bytes()).hexdigest()
def save(p,x):Path(p).write_text(json.dumps(x,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
def inventory(base):
 base=Path(base).resolve();files=[]
 for x in sorted(base.rglob('*')):
  if x.is_file():
   if not x.resolve().is_relative_to(base):raise RuntimeError('External source link forbidden')
   files.append({'path':x.relative_to(base).as_posix(),'sha256':sha(x),'bytes':x.stat().st_size})
 return files

def inspect(manifest):
 allowed={(ROOT/x).resolve() for x in ['admin-panel/src','admin-panel/public','customer-web/src','customer-web/public']};changes=[]
 for group in manifest['roots']:
  base=Path(group['root']).resolve();actual=inventory(base) if group.get('exact_tree') else None
  if base in allowed:
   old={x['path']:x['sha256'] for x in group['files']};new={x['path']:x['sha256'] for x in actual}
   changes.extend(str(base.relative_to(ROOT)/name) for name in sorted(old.keys()|new.keys()) if old.get(name)!=new.get(name));continue
  if actual is not None and {x['path'] for x in actual}!={x['path'] for x in group['files']}:raise RuntimeError('Non-frontend file inventory changed: '+str(base))
  for x in group['files']:
   file=base/x['path']
   if not file.is_file() or sha(file)!=x['sha256']:raise RuntimeError('Backend/runtime/dependency/env/build changes require separate review: '+str(file))
 return changes

def main():
 with ExitStack() as leases:return command_main(leases)

def command_main(leases):
 parser=argparse.ArgumentParser();parser.add_argument('action',choices=['check','build','review-development']);args=parser.parse_args();file=ROOT/'ops/runtime/private/main-local-profile.json';p=read(file);p['_file']=str(file);a=authorize(p);receipt=verified_receipt(p,a)
 manifest=read(a['gates']['candidate_manifest']['evidence']);changes=inspect(manifest)
 if args.action=='check':print(json.dumps({'core_integrity_pass':True,'frontend_changes':changes,'build_requires_stopped_main':True}));return
 leases.enter_context(command_lock(file.parent/'main-local-family.command.lock',action='frontend '+args.action))
 # Re-read after the shared lease: another completed maintenance action may
 # have published a newer paired release while this command was waiting.
 a=authorize(p);receipt=verified_receipt(p,a);manifest=read(a['gates']['candidate_manifest']['evidence']);changes=inspect(manifest)
 if args.action=='review-development' and not changes:
  if (Path(p['control'])/'coordinator.json').exists() or (Path(p['runtime'])/'state.json').exists():raise RuntimeError('Stop optimized main before selecting development mode')
  print('Frontend source unchanged; existing exact-profile authorization retained');return
 for name in ['main-local-profile.json','main-local-fallback-profile.json']:
  profile=read(file.with_name(name))
  aa=read(profile['approval_file'])
  if not aa.get('owner_authorized_cutover') or aa.get('profile_sha256')!=sha(file.with_name(name)):raise RuntimeError('Exact main/fallback authorization required')
  if (Path(profile['control'])/'coordinator.json').exists()or(Path(profile['runtime'])/'state.json').exists():raise RuntimeError('Stop active main/development with STOP_MAIN_LOCAL_SYSTEM.bat first')
 for port in [8000,5174,5173,6381]:
  with socket.socket() as sock:
   if sock.connect_ex(('127.0.0.1',port))==0:raise RuntimeError('Port still occupied; no unrelated process stopped')
 print('Only frontend src/public changes can be accepted. Backend, runtime, package locks, environment and existing builds are immutable.')
 reviewed={(ROOT/x).resolve():inventory(ROOT/x) for x in ['admin-panel/src','admin-panel/public','customer-web/src','customer-web/public']}
 print('\n'.join(changes) if changes else 'No frontend source difference; rebuild requested by local owner.')
 confirmed='BUILD' if args.action=='build' else 'DEV'
 if input('After your review, type '+confirmed+' to accept frontend-only '+args.action+': ').strip()!=confirmed:raise RuntimeError('Cancelled without build or authorization changes')
 if any(inventory(base)!=snapshot for base,snapshot in reviewed.items()):raise RuntimeError('Frontend changed after review; inspect it again before accepting')
 stamp=datetime.datetime.now().strftime('%Y%m%d-%H%M%S');folder=ROOT/'ops/runtime/private/frontend-maintenance'/stamp;folder.mkdir(parents=True,exist_ok=False)
 for name in ['main-local-profile.json','main-local-fallback-profile.json']:
  pp=read(file.with_name(name));af=Path(pp['approval_file']);shutil.copy2(af,folder/af.name);rf=Path(pp['runtime'])/'activation-receipt.json'
  if rf.exists():shutil.copy2(rf,folder/(name+'.receipt.json'))
 shutil.copy2(a['gates']['candidate_manifest']['evidence'],folder/'previous-manifest.json');shutil.copy2(Path(p['release_root'])/'active-release.json',folder/'previous-release.json')
 if args.action=='build':
  watched={(ROOT/x).resolve():inventory(ROOT/x) for x in ['admin-panel/src','admin-panel/public','customer-web/src','customer-web/public']}
  previous_pointer=read(Path(p['release_root'])/'active-release.json')
  engine.build(p)
  if any(inventory(base)!=snapshot for base,snapshot in watched.items()):
   engine.write(Path(p['release_root'])/'active-release.json',previous_pointer)
   raise RuntimeError('Frontend changed during build; previous asset pointer restored, no authorization changed. Review and build again')
 release=Path(read(Path(p['release_root'])/'active-release.json')['path']).resolve();new=copy.deepcopy(manifest)
 allowed={(ROOT/x).resolve() for x in ['admin-panel/src','admin-panel/public','customer-web/src','customer-web/public']};release_root=Path(p['release_root']).resolve()
 for group in new['roots']:
  base=Path(group['root']).resolve()
  if base in allowed:group['files']=inventory(base)
  elif base.is_relative_to(release_root):group['root']=str(release);group['files']=inventory(release)
  else:
   for x in group['files']:
    if (base/x['path']).resolve()==(release_root/'active-release.json').resolve():x.update(sha256=sha(release_root/'active-release.json'),bytes=(release_root/'active-release.json').stat().st_size)
 new['time']=datetime.datetime.now().astimezone().isoformat();new['maintenance_scope']='Local operator reviewed frontend-only '+args.action+'; no backend/dependency/config changes';new['frontend_production_build_synchronized']=args.action=='build';target=folder/'candidate-manifest.json';save(target,new)
 # Preserve actual activation time/status; record a frontend-only authorization
 # revision, never manufacture a fallback health/enrollment receipt.
 for name in ['main-local-profile.json','main-local-fallback-profile.json']:
  pp=read(file.with_name(name));pp['_file']=str(file.with_name(name));af=Path(pp['approval_file']);aa=read(af);aa['gates']['candidate_manifest']={'status':'PASS','evidence':str(target),'sha256':sha(target)}
  if args.action=='review-development' and name=='main-local-profile.json':aa['gates']['candidate_manifest']['status']='PENDING_BUILD'
  if name.startswith('main-local-fallback'):
   aa['operational_anchor']={'profile':str(file),'profile_sha256':sha(file),'approval_sha256':sha(p['approval_file'])}
  save(af,aa);rf=Path(pp['runtime'])/'activation-receipt.json'
  if rf.exists():
   rr=read(rf);prior=sha(rf);rr.update(approval_sha256=sha(af),candidate_manifest_sha256=sha(target),authorization_revision={'scope':'Frontend-only local owner '+confirmed+' confirmation','previous_receipt_sha256':prior,'owner':getpass.getuser(),'time':new['time'],'backend_and_profile_unchanged':True})
   if rr['status']=='MAIN_OPERATIONAL_FALLBACK_ACTIVATION_COMPLETED':rr['authority']=operational_fallback(pp,aa)
   save(rf,rr)
 save(folder/'owner-review.json',{'owner':getpass.getuser(),'confirmed':confirmed,'time':new['time'],'frontend_changes':changes,'backend_vendor_runtime_environment_unchanged':True,'real_database_operations':False,'new_frontend_E2E_not_claimed':True})
 print('Frontend-only authorization recorded. '+('Use START_MAIN_LOCAL_SYSTEM.bat.' if args.action=='build' else 'Development source accepted; production START remains blocked until BUILD.')+' Old assets and data preserved.')

if __name__=='__main__':
 try:main()
 except KeyboardInterrupt:print('Frontend review cancelled; runtime command lease released.',file=sys.stderr);sys.exit(130)
 except Exception as error:print('FRONTEND BUILD BLOCKED: '+str(error),file=sys.stderr);sys.exit(1)
