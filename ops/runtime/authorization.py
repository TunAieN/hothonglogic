"""Initial cutover window, then exact enrolled-profile daily restarts."""
from pathlib import Path
import json,hashlib,time,os,uuid

def digest(path):return hashlib.sha256(Path(path).read_bytes()).hexdigest()

def operational_fallback(p,approval=None):
 approval=approval or json.loads(Path(p['approval_file']).read_text(encoding='utf-8-sig'))
 if p.get('http_mode')!='development' or not approval.get('allow_fallback_from_enrolled_main'):return None
 if not approval.get('owner_authorized_cutover')or not approval.get('allow_operational_restart')or approval.get('profile_sha256')!=digest(p['_file']):raise RuntimeError('Exact approved fallback required')
 anchor=approval.get('operational_anchor',{});file=Path(anchor['profile']);base=json.loads(file.read_text(encoding='utf-8-sig'));base['_file']=str(file)
 if base.get('http_mode')!='optimized' or digest(file)!=anchor.get('profile_sha256')or digest(base['approval_file'])!=anchor.get('approval_sha256'):raise RuntimeError('Enrolled primary authority changed')
 for key in ['backend','db_port','db_name','ports','source_env_path','redis_settings_path','redis_data','redis_checkpoint','business_storage_path','usage_purpose']:
  if base[key]!=p[key]:raise RuntimeError('Fallback must preserve primary source/database/persistence')
 if any(base[key]==p[key] for key in ['runtime','control','session_cookie']):raise RuntimeError('Fallback isolation required')
 parent=json.loads(Path(base['approval_file']).read_text(encoding='utf-8-sig'))
 if not parent.get('owner_authorized_cutover')or not parent.get('allow_operational_restart')or parent.get('profile_sha256')!=digest(file):raise RuntimeError('Primary operational authorization missing')
 receipt=verified_receipt(base,parent)
 if receipt.get('status')!='MAIN_INITIAL_ACTIVATION_COMPLETED' or parent['gates']['candidate_manifest']['sha256']!=approval['gates']['candidate_manifest']['sha256']:raise RuntimeError('Fallback source must match actually enrolled primary')
 return {'profile_sha256':digest(file),'approval_sha256':digest(base['approval_file']),'receipt_sha256':digest(Path(base['runtime'])/'activation-receipt.json')}

def verified_receipt(p,approval):
 if approval.get("authority_upgrade_consignment"):return verify_consignment_upgrade(p,approval)
 if approval.get("authority_upgrade_091"):return verify_upgrade091(p,approval)
 row=json.loads((Path(p['runtime'])/'activation-receipt.json').read_text(encoding='utf-8'))
 expected={'format':1,'profile_sha256':digest(p['_file']),'approval_sha256':digest(p['approval_file']),'candidate_manifest_sha256':approval.get('gates',{}).get('candidate_manifest',{}).get('sha256')}
 if any(row.get(k)!=v for k,v in expected.items()):raise RuntimeError('Activation receipt identity changed; explicit review required')
 if row.get('status')=='MAIN_OPERATIONAL_FALLBACK_ACTIVATION_COMPLETED':
  authority=operational_fallback(p,approval)
  if not authority or row.get('authority')!=authority:raise RuntimeError('Fallback enrolled-primary authority changed')
 elif row.get('status')!='MAIN_INITIAL_ACTIVATION_COMPLETED' or not approval.get('window_start_epoch',0)<=row.get('activated_epoch',0)<=approval.get('window_end_epoch',0):raise RuntimeError('Receipt was not issued under approved authority')
 return row

def authorize(p):
 approval_path=Path(p['approval_file']);approval=json.loads(approval_path.read_text(encoding='utf-8-sig'))
 if approval.get('profile_sha256')!=digest(p['_file'])or not approval.get('owner_authorized_cutover'):raise RuntimeError('Owner-approved exact profile required')
 if approval.get('window_start_epoch',0)<=time.time()<=approval.get('window_end_epoch',0):return approval
 receipt=Path(p['runtime'])/'activation-receipt.json'
 if not approval.get('allow_operational_restart'):raise RuntimeError('Operational restart not authorized')
 if receipt.is_file():verified_receipt(p,approval)
 elif not operational_fallback(p,approval):raise RuntimeError('Outside initial cutover window; no enrolled operational restart')
 return approval

def enroll(p):
 if p['scope']!='main':return
 approval=authorize(p);receipt=Path(p['runtime'])/'activation-receipt.json'
 if receipt.exists():return
 if not approval.get('allow_operational_restart'):return
 stamp=time.time()
 authority=None
 if not approval.get('window_start_epoch',0)<=stamp<=approval.get('window_end_epoch',0):
  authority=operational_fallback(p,approval)
  if not authority:raise RuntimeError('Initial activation window expired before runtime health passed')
 row={'format':1,'status':'MAIN_INITIAL_ACTIVATION_COMPLETED','profile_sha256':digest(p['_file']),'approval_sha256':digest(p['approval_file']),'candidate_manifest_sha256':approval['gates']['candidate_manifest']['sha256'],'activated_epoch':stamp}
 if authority:row.update(status='MAIN_OPERATIONAL_FALLBACK_ACTIVATION_COMPLETED',authority=authority)
 temp=receipt.with_name(receipt.name+'.'+uuid.uuid4().hex+'.tmp');temp.write_text(json.dumps(row,indent=2),encoding='utf-8');os.replace(temp,receipt)

# Exact091 owner authority enrollment extension. Original activation receipts
# remain byte-identical; this accepts a separate, explicit owner upgrade record.
_UPGRADE091_BEFORE = {'C:\\laragon\\www\\extention\\ops\\runtime\\private\\development-policy.json': 'f8313dba734e9bdd9394533b77c1738e211c5e58162149ef8b7d29908965709a', 'C:\\laragon\\www\\extention\\ops\\runtime\\private\\main-local-profile.json': '17694c0231dad774e79388a502fe07a66418cf316f93e33ad06a315b5a47c855', 'C:\\laragon\\www\\extention\\ops\\runtime\\private\\main-local-owner-approval.json': 'd360ce0bcd45f1c2aa8e22ef2a5456ba3238f30955f8a31d145f1ae1486f9cc8', 'C:\\laragon\\www\\extention\\ops\\runtime\\private\\main-local-state\\activation-receipt.json': '0fbd0e9c0afbc5c1da8967505e055b9644c575a914c2e108d17c481d103703ec', 'C:\\laragon\\www\\extention\\ops\\runtime\\private\\main-local-fallback-profile.json': 'c0f99df04cb64301521359742d7dc812b2a49c38bf85c1842e2b9083b12a350c', 'C:\\laragon\\www\\extention\\ops\\runtime\\private\\main-local-fallback-owner-approval.json': '1f607f0e41b1ca8d10ce1e7331078ee30fcb9c81927013e96f0f64f3eacf7e61', 'C:\\laragon\\www\\extention\\ops\\runtime\\private\\main-local-fallback-state\\activation-receipt.json': '0ea6b487c3c56e6a36978c5373470735ecba5ded8e09d658172251ffda3038d7', 'C:\\laragon\\www\\extention\\ops\\dev_review.py': 'cd039651c9452f8c907e9b77c607801d49c6a637b0fd4762ac529b0d01be4d8a', 'C:\\laragon\\www\\extention\\ops\\runtime\\authorization.py': '595c528290c090c7e8429ac2c9cc7cbe5fd20fe09dde585b949c6224d2d7428d', 'C:\\laragon\\www\\extention\\ops\\runtime\\authorization.php': 'a1369e39b591577ee2a5e8350cb77f84dd8b9e3d5681dc1504e6870bc60011f2'}
def verify_upgrade091(p, approval):
    ref=approval['authority_upgrade_091'];record=Path(ref['path'])
    if digest(record)!=ref['sha256']:raise RuntimeError('091 enrollment record integrity')
    cert=json.loads(record.read_text(encoding='utf-8'))
    if cert['kind']!='OWNER_APPROVED_EXACT091_AUTHORITY_ENROLLMENT' or cert['runner_after']!='1b556a93edf64dbd1c80ae9233b004d011990752be942467583d25278277b3f0':raise RuntimeError('Unknown upgrade authority')
    if cert['owner_confirmation']!='APPLY091 '+cert['upgrader_sha256'] or digest(cert['upgrader_path'])!=cert['upgrader_sha256']:raise RuntimeError('Exact operator confirmation required')
    old={}
    if set(cert['before'])!=set(_UPGRADE091_BEFORE):raise RuntimeError('Upgrade predecessor set changed')
    for file,expected in _UPGRADE091_BEFORE.items():
        item=cert['before'][file]
        if item['sha256']!=expected or digest(item['archive'])!=expected:raise RuntimeError('Immutable predecessor changed')
        old[file]=Path(item['archive']).read_bytes()
    root=Path(__file__).resolve().parents[2];policy=str(root/'ops/runtime/private/development-policy.json')
    before=json.loads(old[policy].decode('utf-8-sig'));current=json.loads(Path(policy).read_text(encoding='utf-8-sig'))
    for logical in ['ops/dev_review.py','ops/runtime/authorization.py','ops/runtime/authorization.php']:
        before['groups']['backend'][logical]=digest(root/logical)
    if current!=before or digest(policy)!=cert['policy_after_sha256']:raise RuntimeError('Out-of-scope baseline delta')
    if current['groups']['backend']['ops/dev_review.py']!=cert['runner_after']:raise RuntimeError('Runner fingerprint changed')
    profile=str(Path(p['_file']));af=str(Path(p['approval_file']));rf=str(Path(p['runtime'])/'activation-receipt.json')
    if digest(profile)!=_UPGRADE091_BEFORE[profile] or digest(rf)!=_UPGRADE091_BEFORE[rf]:raise RuntimeError('Original profile/receipt must remain immutable')
    expected=json.loads(old[af].decode('utf-8-sig'));expected['development_policy']['sha256']=digest(policy);expected['authority_upgrade_091']=ref
    if p.get('http_mode')=='development':
        primary=expected['operational_anchor']['profile'];base=json.loads(Path(primary).read_text(encoding='utf-8-sig'));base['_file']=primary
        parent=json.loads(Path(base['approval_file']).read_text(encoding='utf-8-sig'))
        verify_upgrade091(base,parent)
        expected['operational_anchor']['approval_sha256']=digest(base['approval_file'])
    if expected!=approval:raise RuntimeError('Out-of-scope approval delta')
    # Exact hard-pinned old receipt attests only its original health facts.
    # The separate record attests owner authority revision, never fresh health.
    return json.loads(old[rf].decode('utf-8'))

CONSIGNMENT_PREDECESSOR = {'ops/runtime/private/development-policy.json': 'b31e4ee8de33b360c1ea69ada44adecbba062fe53bee8d5304adfcb22147bdbd', 'ops/dev_review.py': '1b556a93edf64dbd1c80ae9233b004d011990752be942467583d25278277b3f0', 'ops/runtime/authorization.py': 'f3c77f462d0eeae7c5800efd76b85fb40d1e5de6a27e2c094a18740334862d18', 'ops/runtime/authorization.php': '59e641b82f6398cd967e0fc8888a1b532c9f67dc673c4400f1b357cdac4651ca', 'ops/runtime/private/main-local-profile.json': '17694c0231dad774e79388a502fe07a66418cf316f93e33ad06a315b5a47c855', 'ops/runtime/private/main-local-owner-approval.json': '454ebf276fba2db3a5d33f88d8b234ca6b9f1b5aa8df25f651ab27f7a3b847c3', 'ops/runtime/private/main-local-state/activation-receipt.json': '0fbd0e9c0afbc5c1da8967505e055b9644c575a914c2e108d17c481d103703ec', 'ops/runtime/private/main-local-fallback-profile.json': 'c0f99df04cb64301521359742d7dc812b2a49c38bf85c1842e2b9083b12a350c', 'ops/runtime/private/main-local-fallback-owner-approval.json': 'd9bb522c676a265877f6aa49731c2e1d41895acce93aed6232e5807089836754', 'ops/runtime/private/main-local-fallback-state/activation-receipt.json': '0ea6b487c3c56e6a36978c5373470735ecba5ded8e09d658172251ffda3038d7'}
CONSIGNMENT_AUTHORITY_FILES = [['ops/runtime/private/main-local-profile.json', 'ops/runtime/private/main-local-owner-approval.json', 'ops/runtime/private/main-local-state/activation-receipt.json'], ['ops/runtime/private/main-local-fallback-profile.json', 'ops/runtime/private/main-local-fallback-owner-approval.json', 'ops/runtime/private/main-local-fallback-state/activation-receipt.json']]

def verify_consignment_upgrade(p, approval):
    root = Path(__file__).resolve().parents[2]
    private = root/'ops/runtime/private'
    transaction = private/'authority-consignment-main-pilot'
    certificate = transaction/'enrollment.json'
    ref = {'path': str(certificate), 'sha256': digest(certificate)}
    if approval.get('authority_upgrade_consignment') != ref:
        raise RuntimeError('Consignment enrollment reference mismatch')
    cert = json.loads(certificate.read_bytes())
    manifest = transaction/'reviewed-package.json'
    if (
        cert.get('kind') != 'EXACT_CONSIGNMENT_DEVELOPMENT_ENROLLMENT'
        or digest(manifest) != cert.get('package_sha256')
        or cert.get('owner_confirmation') != 'APPLY-CONSIGNMENT ' + cert['package_sha256']
    ):
        raise RuntimeError('Exact consignment owner authorization required')
    old = {}
    for name, expected in CONSIGNMENT_PREDECESSOR.items():
        archived = transaction/'before'/name
        if digest(archived) != expected:
            raise RuntimeError('Consignment predecessor changed: ' + name)
        old[name] = archived.read_bytes()
    policy_name = 'ops/runtime/private/development-policy.json'
    current_policy = root/policy_name
    expected_policy = json.loads(old[policy_name])
    package = json.loads(manifest.read_bytes())
    for name in ['ops/dev_review.py', 'ops/runtime/authorization.py', 'ops/runtime/authorization.php']:
        actual = digest(root/name)
        if package['payload'][name] != actual:
            raise RuntimeError('Consignment enrollment code changed: ' + name)
        expected_policy['groups']['backend'][name] = actual
    if json.loads(current_policy.read_bytes()) != expected_policy or cert.get('policy_sha256') != digest(current_policy):
        raise RuntimeError('Unexpected consignment policy delta')
    profiles = CONSIGNMENT_AUTHORITY_FILES
    selected = Path(p['_file']).resolve()
    if selected not in [root / bundle[0] for bundle in profiles]:
        raise RuntimeError('Unknown consignment Main profile')
    parent_approval_hash = None
    selected_receipt = None
    for profile_path, approval_path, receipt_path in profiles:
        if digest(root/profile_path) != CONSIGNMENT_PREDECESSOR[profile_path] or digest(root/receipt_path) != CONSIGNMENT_PREDECESSOR[receipt_path]:
            raise RuntimeError('Original Main profile or activation receipt changed')
        expected = json.loads(old[approval_path])
        expected['development_policy']['sha256'] = digest(current_policy)
        expected['authority_upgrade_consignment'] = ref
        if parent_approval_hash is not None:
            expected['operational_anchor']['approval_sha256'] = parent_approval_hash
        actual = json.loads((root/approval_path).read_bytes())
        if actual != expected:
            raise RuntimeError('Unexpected consignment approval delta')
        if root/profile_path == selected:
            disk_profile = json.loads(old[profile_path])
            runtime_mode_keys = {'_backend_dev', '_frontend_dev'} & p.keys()
            if runtime_mode_keys and (
                disk_profile.get('http_mode') != 'development'
                or len(runtime_mode_keys) != 1
                or p[next(iter(runtime_mode_keys))] is not True
            ):
                raise RuntimeError('Invalid coordinator Development mode metadata')
            projection = {key: value for key, value in p.items() if key != '_file' and key not in runtime_mode_keys}
            if actual != approval or disk_profile != projection:
                raise RuntimeError('Selected consignment profile/approval mismatch')
            selected_receipt = json.loads(old[receipt_path])
        parent_approval_hash = digest(root/approval_path)
    return selected_receipt
