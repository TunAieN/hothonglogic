"""Thin CLI adapter to the existing enrolled runtime coordinator."""
from pathlib import Path
import argparse,subprocess,sys,json
ROOT=Path(__file__).resolve().parent.parent

def main():
 p=argparse.ArgumentParser(description='Control the existing owned backend/runtime coordinator')
 p.add_argument('action',choices=['start','optimized','dev','backend-dev','backend-stop','stop','restart','status']);p.add_argument('--component',choices=['system','backend','admin','customer'],default='system');p.add_argument('--open',action='store_true');args=p.parse_args()
 profile=ROOT/'ops/runtime/private/main-local-profile.json'
 if args.action=='dev':
  # Existing source-review transaction; never auto-sign frontend edits.
  subprocess.run([sys.executable,str(ROOT/'ops/frontend_local.py'),'review-development'],check=True)
 action={'optimized':'start','dev':'start','backend-dev':'start','backend-stop':'stop'}.get(args.action,args.action)
 command=[sys.executable,str(ROOT/'ops/main_local.py'),action,'--profile',str(profile),'--active-profile']
 if args.action=='optimized':command+=['--require-mode','optimized']
 if args.action=='dev':command+=['--require-mode','frontend-development']
 if args.action in ['backend-dev','backend-stop']:command+=['--require-mode','backend-development']
 if not args.open:command+=['--no-browser']
 result=subprocess.run(command)
 if result.returncode:return result.returncode
 backend_dev=args.action=='backend-dev'
 if args.action in ['start','restart']:
  for file in [profile,profile.with_name('main-local-fallback-profile.json')]:
   config=json.loads(file.read_text(encoding='utf-8-sig'));state=Path(config['runtime'])/'state.json'
   if state.exists()and json.loads(state.read_text())['mode']=='backend-development':backend_dev=True
 if backend_dev:
  print('Backend only: http://127.0.0.1:8000 (Apache/OPcache/Redis/schema cache). No frontend started. Backend runs in background; php artisan dev:stop stops it.')
  import dev_policy
  if dev_policy.load().get('pending_schema'):print('QA-reviewed migration definition only: manual receipts return503 if migration089 is absent. No migration3310 was executed. See php artisan dev:check.')
  return 0
 if args.action in ['start','optimized','dev','restart']:
  print('Shared runtime: backend8000 / Admin5174 / Customer5173. No independent component writer was started.',flush=True)
  targets={'backend':'http://127.0.0.1:8000','admin':'http://127.0.0.1:5174','customer':'http://127.0.0.1:5173'}
  for component,url in targets.items():
   if args.component in ['system',component]:print(component+': '+url,flush=True)
 return 0

if __name__=='__main__':
 try:sys.exit(main())
 except KeyboardInterrupt:
  print('Runtime command cancelled. No forced runtime stop; check system:status before another command.',file=sys.stderr);sys.exit(130)
 except subprocess.CalledProcessError as error:sys.exit(error.returncode or 1)
