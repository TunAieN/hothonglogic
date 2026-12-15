<?php
// Same initial-window / enrolled-profile policy as authorization.py.
function vtoOperationalFallback(array $p, string $profileFile, array $approval): ?array
{
    if (($p['http_mode'] ?? '') !== 'development' || empty($approval['allow_fallback_from_enrolled_main'])) return null;
    if (empty($approval['owner_authorized_cutover']) || empty($approval['allow_operational_restart']) || $approval['profile_sha256'] !== hash_file('sha256', $profileFile)) throw new RuntimeException('Exact approved fallback required');
    $anchor = $approval['operational_anchor'];
    $base = json_decode(file_get_contents($anchor['profile']), true, 512, JSON_THROW_ON_ERROR);
    if (($base['http_mode'] ?? '') !== 'optimized' || hash_file('sha256', $anchor['profile']) !== $anchor['profile_sha256'] || hash_file('sha256', $base['approval_file']) !== $anchor['approval_sha256']) throw new RuntimeException('Enrolled primary authority changed');
    foreach (['backend','db_port','db_name','ports','source_env_path','redis_settings_path','redis_data','redis_checkpoint','business_storage_path','usage_purpose'] as $key) if ($base[$key] !== $p[$key]) throw new RuntimeException('Fallback must preserve primary source/database/persistence');
    foreach (['runtime','control','session_cookie'] as $key) if ($base[$key] === $p[$key]) throw new RuntimeException('Fallback isolation required');
    $parent = json_decode(file_get_contents($base['approval_file']), true, 512, JSON_THROW_ON_ERROR);
    if (empty($parent['owner_authorized_cutover']) || empty($parent['allow_operational_restart']) || $parent['profile_sha256'] !== hash_file('sha256', $anchor['profile'])) throw new RuntimeException('Primary operational authority missing');
    $receipt = vtoVerifiedReceipt($base, $anchor['profile'], $parent);
    if ($receipt['status'] !== 'MAIN_INITIAL_ACTIVATION_COMPLETED' || $parent['gates']['candidate_manifest']['sha256'] !== $approval['gates']['candidate_manifest']['sha256']) throw new RuntimeException('Fallback source must match enrolled primary');
    return ['profile_sha256'=>hash_file('sha256',$anchor['profile']), 'approval_sha256'=>hash_file('sha256',$base['approval_file']), 'receipt_sha256'=>hash_file('sha256',$base['runtime'].'/activation-receipt.json')];
}

function vtoVerifiedReceipt(array $p, string $profileFile, array $approval): array
{
    if (!empty($approval["authority_upgrade_consignment"])) return vtoVerifyConsignmentUpgrade($p,$profileFile,$approval);
    if (!empty($approval["authority_upgrade_091"])) return vtoVerifyUpgrade091($p,$profileFile,$approval);
    $receipt = json_decode(file_get_contents($p['runtime'].'/activation-receipt.json'), true, 512, JSON_THROW_ON_ERROR);
    $expected = ['format'=>1, 'profile_sha256'=>hash_file('sha256',$profileFile), 'approval_sha256'=>hash_file('sha256',$p['approval_file']), 'candidate_manifest_sha256'=>$approval['gates']['candidate_manifest']['sha256'] ?? null];
    foreach ($expected as $key=>$value) if (($receipt[$key] ?? null) !== $value) throw new RuntimeException('Operational receipt identity changed');
    if (($receipt['status'] ?? '') === 'MAIN_OPERATIONAL_FALLBACK_ACTIVATION_COMPLETED') {
        $authority=vtoOperationalFallback($p,$profileFile,$approval);
        if (!$authority || ($receipt['authority'] ?? null) !== $authority) throw new RuntimeException('Fallback enrolled-primary authority changed');
    } elseif (($receipt['status'] ?? '') !== 'MAIN_INITIAL_ACTIVATION_COMPLETED' || ($receipt['activated_epoch'] ?? 0)<($approval['window_start_epoch'] ?? PHP_INT_MAX) || ($receipt['activated_epoch'] ?? 0)>($approval['window_end_epoch'] ?? 0)) throw new RuntimeException('Receipt not issued under approved authority');
    return $receipt;
}

function vtoAuthorizeMain(array $p, string $profileFile): array
{
    $approval = json_decode(file_get_contents($p['approval_file']), true, 512, JSON_THROW_ON_ERROR);
    if (empty($approval['owner_authorized_cutover']) || ($approval['profile_sha256'] ?? '') !== hash_file('sha256', $profileFile)) {
        throw new RuntimeException('Exact owner-approved main profile required');
    }
    $start = $approval['window_start_epoch'] ?? PHP_INT_MAX;
    $end = $approval['window_end_epoch'] ?? 0;
    if (time() >= $start && time() <= $end) return $approval;
    $file = $p['runtime'].'/activation-receipt.json';
    if (empty($approval['allow_operational_restart'])) throw new RuntimeException('Operational restart not authorized');
    if (is_file($file)) vtoVerifiedReceipt($p,$profileFile,$approval);
    elseif (!vtoOperationalFallback($p,$profileFile,$approval)) throw new RuntimeException('Outside cutover window; no operational enrollment');
    return $approval;
}

// Separate exact091 owner enrollment; never edits or re-signs activation receipts.
function vtoVerifyUpgrade091(array $p,string $profileFile,array $approval): array {
    $pins=json_decode('{"C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\development-policy.json":"f8313dba734e9bdd9394533b77c1738e211c5e58162149ef8b7d29908965709a","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\main-local-profile.json":"17694c0231dad774e79388a502fe07a66418cf316f93e33ad06a315b5a47c855","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\main-local-owner-approval.json":"d360ce0bcd45f1c2aa8e22ef2a5456ba3238f30955f8a31d145f1ae1486f9cc8","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\main-local-state\\\\activation-receipt.json":"0fbd0e9c0afbc5c1da8967505e055b9644c575a914c2e108d17c481d103703ec","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\main-local-fallback-profile.json":"c0f99df04cb64301521359742d7dc812b2a49c38bf85c1842e2b9083b12a350c","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\main-local-fallback-owner-approval.json":"1f607f0e41b1ca8d10ce1e7331078ee30fcb9c81927013e96f0f64f3eacf7e61","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\private\\\\main-local-fallback-state\\\\activation-receipt.json":"0ea6b487c3c56e6a36978c5373470735ecba5ded8e09d658172251ffda3038d7","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\dev_review.py":"cd039651c9452f8c907e9b77c607801d49c6a637b0fd4762ac529b0d01be4d8a","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\authorization.py":"595c528290c090c7e8429ac2c9cc7cbe5fd20fe09dde585b949c6224d2d7428d","C:\\\\laragon\\\\www\\\\extention\\\\ops\\\\runtime\\\\authorization.php":"a1369e39b591577ee2a5e8350cb77f84dd8b9e3d5681dc1504e6870bc60011f2"}',true,512,JSON_THROW_ON_ERROR);
    $ref=$approval['authority_upgrade_091'];
    if(hash_file('sha256',$ref['path'])!==$ref['sha256'])throw new RuntimeException('091 enrollment record integrity');
    $cert=json_decode(file_get_contents($ref['path']),true,512,JSON_THROW_ON_ERROR);
    if($cert['kind']!=='OWNER_APPROVED_EXACT091_AUTHORITY_ENROLLMENT'||$cert['runner_after']!=='1b556a93edf64dbd1c80ae9233b004d011990752be942467583d25278277b3f0')throw new RuntimeException('Unknown upgrade authority');
    if($cert['owner_confirmation']!=='APPLY091 '.$cert['upgrader_sha256']||hash_file('sha256',$cert['upgrader_path'])!==$cert['upgrader_sha256'])throw new RuntimeException('Exact operator confirmation required');
    if(count($cert['before'])!==count($pins))throw new RuntimeException('Upgrade predecessor set changed');
    $old=[];foreach($pins as $file=>$expected){$item=$cert['before'][$file]??null;if(!$item||$item['sha256']!==$expected||hash_file('sha256',$item['archive'])!==$expected)throw new RuntimeException('Immutable predecessor changed');$old[$file]=file_get_contents($item['archive']);}
    $root=dirname(__DIR__,2);$policy=$root.'/ops/runtime/private/development-policy.json';$pk=str_replace('/',DIRECTORY_SEPARATOR,$policy);
    $before=json_decode($old[$pk],true,512,JSON_THROW_ON_ERROR);$current=json_decode(file_get_contents($policy),true,512,JSON_THROW_ON_ERROR);
    foreach(['ops/dev_review.py','ops/runtime/authorization.py','ops/runtime/authorization.php'] as $logical)$before['groups']['backend'][$logical]=hash_file('sha256',$root.'/'.$logical);
    if($before!==$current||hash_file('sha256',$policy)!==$cert['policy_after_sha256'])throw new RuntimeException('Out-of-scope baseline delta');
    if($current['groups']['backend']['ops/dev_review.py']!==$cert['runner_after'])throw new RuntimeException('Runner fingerprint changed');
    $profileFile=str_replace('/',DIRECTORY_SEPARATOR,$profileFile);$af=str_replace('/',DIRECTORY_SEPARATOR,$p['approval_file']);$rf=str_replace('/',DIRECTORY_SEPARATOR,$p['runtime'].'/activation-receipt.json');
    if(hash_file('sha256',$profileFile)!==$pins[$profileFile]||hash_file('sha256',$rf)!==$pins[$rf])throw new RuntimeException('Original profile/receipt must remain immutable');
    $expected=json_decode($old[$af],true,512,JSON_THROW_ON_ERROR);$expected['development_policy']['sha256']=hash_file('sha256',$policy);$expected['authority_upgrade_091']=$ref;
    if(($p['http_mode']??'')==='development'){$primary=$expected['operational_anchor']['profile'];$base=json_decode(file_get_contents($primary),true,512,JSON_THROW_ON_ERROR);$parent=json_decode(file_get_contents($base['approval_file']),true,512,JSON_THROW_ON_ERROR);vtoVerifyUpgrade091($base,$primary,$parent);$expected['operational_anchor']['approval_sha256']=hash_file('sha256',$base['approval_file']);}
    if($expected!==$approval)throw new RuntimeException('Out-of-scope approval delta');
    return json_decode($old[$rf],true,512,JSON_THROW_ON_ERROR);
}

function vtoVerifyConsignmentUpgrade(array $p, string $profileFile, array $approval): array
{
    $root = dirname(__DIR__, 2);
    $transaction = $root.DIRECTORY_SEPARATOR.'ops'.DIRECTORY_SEPARATOR.'runtime'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'authority-consignment-main-pilot';
    $certificate = $transaction.DIRECTORY_SEPARATOR.'enrollment.json';
    $ref = ['path' => $certificate, 'sha256' => hash_file('sha256', $certificate)];
    if (($approval['authority_upgrade_consignment'] ?? null) !== $ref) throw new RuntimeException('Consignment enrollment reference mismatch');
    $load = fn(string $file) => json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
    $cert = $load($certificate);
    $manifest = $transaction.'/reviewed-package.json';
    if (($cert['kind'] ?? '') !== 'EXACT_CONSIGNMENT_DEVELOPMENT_ENROLLMENT'
        || hash_file('sha256', $manifest) !== ($cert['package_sha256'] ?? null)
        || ($cert['owner_confirmation'] ?? null) !== 'APPLY-CONSIGNMENT '.$cert['package_sha256']) {
        throw new RuntimeException('Exact consignment owner authorization required');
    }
    $pins = json_decode('{"ops/runtime/private/development-policy.json": "b31e4ee8de33b360c1ea69ada44adecbba062fe53bee8d5304adfcb22147bdbd", "ops/dev_review.py": "1b556a93edf64dbd1c80ae9233b004d011990752be942467583d25278277b3f0", "ops/runtime/authorization.py": "f3c77f462d0eeae7c5800efd76b85fb40d1e5de6a27e2c094a18740334862d18", "ops/runtime/authorization.php": "59e641b82f6398cd967e0fc8888a1b532c9f67dc673c4400f1b357cdac4651ca", "ops/runtime/private/main-local-profile.json": "17694c0231dad774e79388a502fe07a66418cf316f93e33ad06a315b5a47c855", "ops/runtime/private/main-local-owner-approval.json": "454ebf276fba2db3a5d33f88d8b234ca6b9f1b5aa8df25f651ab27f7a3b847c3", "ops/runtime/private/main-local-state/activation-receipt.json": "0fbd0e9c0afbc5c1da8967505e055b9644c575a914c2e108d17c481d103703ec", "ops/runtime/private/main-local-fallback-profile.json": "c0f99df04cb64301521359742d7dc812b2a49c38bf85c1842e2b9083b12a350c", "ops/runtime/private/main-local-fallback-owner-approval.json": "d9bb522c676a265877f6aa49731c2e1d41895acce93aed6232e5807089836754", "ops/runtime/private/main-local-fallback-state/activation-receipt.json": "0ea6b487c3c56e6a36978c5373470735ecba5ded8e09d658172251ffda3038d7"}', true, 512, JSON_THROW_ON_ERROR);
    $profiles = json_decode('[["ops/runtime/private/main-local-profile.json", "ops/runtime/private/main-local-owner-approval.json", "ops/runtime/private/main-local-state/activation-receipt.json"], ["ops/runtime/private/main-local-fallback-profile.json", "ops/runtime/private/main-local-fallback-owner-approval.json", "ops/runtime/private/main-local-fallback-state/activation-receipt.json"]]', true, 512, JSON_THROW_ON_ERROR);
    $old = [];
    foreach ($pins as $name => $expected) {
        $archive = $transaction.'/before/'.$name;
        if (hash_file('sha256', $archive) !== $expected) throw new RuntimeException('Consignment predecessor changed');
        if (str_ends_with($name, '.json')) $old[$name] = $load($archive);
    }
    $policyName = 'ops/runtime/private/development-policy.json';
    $policyFile = $root.'/'.$policyName;
    $policyHash = hash_file('sha256', $policyFile);
    $expectedPolicy = $old[$policyName];
    $package = $load($manifest);
    foreach (['ops/dev_review.py', 'ops/runtime/authorization.py', 'ops/runtime/authorization.php'] as $name) {
        $actual = hash_file('sha256', $root.'/'.$name);
        if (($package['payload'][$name] ?? null) !== $actual) throw new RuntimeException('Consignment enrollment code changed');
        $expectedPolicy['groups']['backend'][$name] = $actual;
    }
    if ($expectedPolicy !== $load($policyFile) || $policyHash !== ($cert['policy_sha256'] ?? null)) {
        throw new RuntimeException('Unexpected consignment policy delta');
    }
    $previousApprovalHash = null;
    $selected = null;
    foreach ($profiles as [$profile, $approvalPath, $receiptPath]) {
        if (hash_file('sha256', $root.'/'.$profile) !== $pins[$profile] || hash_file('sha256', $root.'/'.$receiptPath) !== $pins[$receiptPath]) {
            throw new RuntimeException('Original Main profile or activation receipt changed');
        }
        $expected = $old[$approvalPath];
        $expected['development_policy']['sha256'] = $policyHash;
        $expected['authority_upgrade_consignment'] = $ref;
        if ($previousApprovalHash !== null) $expected['operational_anchor']['approval_sha256'] = $previousApprovalHash;
        $actual = $load($root.'/'.$approvalPath);
        if ($actual !== $expected) throw new RuntimeException('Unexpected consignment approval delta');
        if (realpath($profileFile) === realpath($root.'/'.$profile)) {
            if ($actual !== $approval || $old[$profile] !== $p) throw new RuntimeException('Selected consignment profile/approval mismatch');
            $selected = $old[$receiptPath];
        }
        $previousApprovalHash = hash_file('sha256', $root.'/'.$approvalPath);
    }
    if ($selected === null) throw new RuntimeException('Unknown consignment Main profile');
    return $selected;
}
