"""Explicit Development integrity boundary; never promotes edits to Optimized."""
from pathlib import Path
import json,hashlib,re
ROOT=Path(__file__).resolve().parent.parent
PRIVATE=ROOT/'ops/runtime/private'

def sha(path):return hashlib.sha256(Path(path).read_bytes()).hexdigest()
def read(path):return json.loads(Path(path).read_text(encoding='utf-8-sig'))
def profile():
 f=PRIVATE/'main-local-profile.json';return read(f)|{'_file':str(f)}
def load(p=None,with_reviews=True):
 p=p or profile()
 if p.get('scope')=='qa':
  if p['db_port']!=3311 or p['redis_port']!=6382:raise RuntimeError('QA development identity')
  row=p['development_policy'];file=Path(row['path']).resolve()
  if not file.is_relative_to(ROOT/'.codex-artifacts'):raise RuntimeError('QA policy isolation')
 else:
  import sys;sys.path.insert(0,str(ROOT/'ops/runtime'));from authorization import authorize
  row=authorize(p).get('development_policy',{});file=Path(row.get('path','')).resolve()
  if file!=PRIVATE/'development-policy.json':raise RuntimeError('Development policy missing; install reviewed runtime policy first')
 if sha(file)!=row['sha256']:raise RuntimeError('Development policy identity changed')
 data=read(file)
 if data.get('format')!=1 or Path(data['root']).resolve()!=ROOT:raise RuntimeError('Development policy scope')
 # The release-pinned baseline is immutable. Fresh, scoped QA receipts extend
 # Development only; changing them never re-signs an Optimized candidate.
 if with_reviews and p.get('scope')!='qa':
  import dev_review
  data=dev_review.effective(data,row['sha256'])
 return data

def critical_app(relative):
 s=relative.lower()
 # Domain words, not arbitrary substrings (Coffee/Author are ordinary source).
 words=set(re.sub(r'([a-z0-9])([A-Z])',r'\1 \2',relative).lower().replace('/',' ').replace('.',' ').split())
 sensitive={'auth','authentication','payment','payments','repayment','finance','financial','permission','permissions','security','session','sessions','wallet','ledger','fee','fees','refund','voucher','pricing'}
 return s.startswith(('app/http/middleware/','app/providers/','app/console/','app/services/ai/','app/services/redis/','app/services/ratelimiting/','app/services/sessions/','app/services/payments/','app/services/fees/')) or bool(words&sensitive) or 'sepay'in s or bool(re.search(r'database.*guard',s)) or s in ['app/models/user.php','app/models/customer.php','app/models/customeraccount.php','app/models/role.php']

def paths_for(component):
 # Frontend never enumerates or validates backend source/env/config.
 shared=['ops/process_inventory.py','ops/dev_policy.py','ops/dev_components.py','ops/dev-vite.mjs','ops/runtime-cli.mjs','ops/command_lock.py','ops/native_local.py','config/local-development.mjs']
 if component in ['admin','customer']:
  folder='admin-panel'if component=='admin'else'customer-web';base=ROOT/folder
  files=[ROOT/x for x in shared]+[base/x for x in ['package.json','package-lock.json','vite.config.ts'if component=='admin'else'vite.config.js']]
  files+=list(base.glob('.env*'))
  for rel in ['node_modules/.package-lock.json','node_modules/vite/package.json','node_modules/vite/bin/vite.js','node_modules/vite/dist/node/index.js']:
   if(base/rel).is_file():files.append(base/rel)
  return files
 b=ROOT/'logistics-backend';files=[ROOT/x for x in shared+['ops/dev_review.py','ops/dev_review_identity.php','ops/dev_missing_schema.php','ops/dev_syntax.php','ops/dev_reload.py','ops/main_local.py','ops/runtime_cli.py','ops/runtime/runtime.py','ops/runtime/compile.php','ops/runtime/authorization.py','ops/runtime/authorization.php','ops/runtime/RuntimePathsProvider.php','ops/runtime/guard.php','ops/runtime/probe.php','ops/runtime/main-store.php','ops/runtime/process_identity.py','ops/runtime/recovery.py','ops/runtime/health_state.py','ops/runtime/aof_verify.py','ops/runtime/win_resources.py']]
 files += [b/x for x in ['composer.json','composer.lock','phpunit.xml','tests/TestCase.php','bootstrap/app.php','public/index.php']]+list(b.glob('.env*'))
 for folder in ['vendor','config','database','routes','resources/ai']:
  files += [f for f in (b/folder).rglob('*')if f.is_file()]
 files += [f for f in (b/'app').rglob('*.php')if critical_app(f.relative_to(b).as_posix())]
 return files

def build():
 return {'format':1,'root':str(ROOT),'meaning':'Ordinary app/graphql/frontend source is DEV ONLY, never Optimized approval. Database migrations, dependency, config, security/financial and runtime edits require QA/review.',
  'groups':{kind:{f.relative_to(ROOT).as_posix():sha(f)for f in paths_for(kind)}for kind in ['admin','customer','backend']}}

_hash_cache={}
def changes(component,p=None):
 data=load(p,component=='backend');expected=data['groups'][component];files=paths_for(component);actual={f.relative_to(ROOT).as_posix():f for f in files}
 out=[]
 for name in sorted(expected.keys()|actual.keys()):
  if name not in expected:out.append({'path':name,'change':'added'});continue
  if name not in actual:out.append({'path':name,'change':'deleted'});continue
  file=actual[name]
  st=file.stat();stamp=(st.st_mtime_ns,st.st_size);old=_hash_cache.get(str(file))
  value=old[1]if old and old[0]==stamp else sha(file);_hash_cache[str(file)]=(stamp,value)
  if value!=expected[name]:out.append({'path':name,'change':'modified'})
 if component!='backend':return [row|{'category':'frontend dependency/config/runtime','module':component,'action':'Review this frontend protected delta; no backend acceptance required'}for row in out]
 import dev_review
 return [row|dev_review.describe(row['path'])for row in out]

def check(component,p=None):
 rows=changes(component,p)
 if rows:
  detail='\n'.join(f"  {x['change']}: {x['path']} [{x['category']}] — {x['action']}"for x in rows)
  raise RuntimeError('Development '+component+' needs scoped verification:\n'+detail+'\nRun php artisan dev:check for the complete plan. No source reverted.')
 return load(p,component=='backend')

def syntax(p,files=None):
 import subprocess
 files=files if files is not None else list((Path(p['backend'])/'app').rglob('*.php'))+list((Path(p['backend'])/'graphql').rglob('*.graphql'))
 items={str(f):sha(f)for f in files if Path(f).is_file()and str(f).endswith(('.php','.graphql'))}
 # Per-profile parse receipts avoid recompiling every PHP file on every start.
 cache=Path(p['runtime'])/'development-syntax.json'
 accepted=read(cache)if cache.exists()else{}
 changed=[f for f,h in items.items()if accepted.get(f)!=h]
 if not changed:return
 x=subprocess.run([p['php'],str(ROOT/'ops/dev_syntax.php')],input=json.dumps(changed),capture_output=True,text=True,encoding='utf-8',errors='strict',timeout=30,creationflags=0x08000000)
 if x.returncode:raise RuntimeError('PHP/GraphQL syntax check failed: '+x.stdout.strip())
 cache.parent.mkdir(parents=True,exist_ok=True)
 from native_local import write
 write(cache,accepted|items)

def source_state(p):
 b=Path(p['backend']);out={}
 for folder,pattern in [('app','*.php'),('graphql','*.graphql')]:
  for f in(b/folder).rglob(pattern):out[str(f)]=(f.stat().st_mtime_ns,f.stat().st_size)
 return out
