"""Build a source-only candidate from HEAD plus explicitly scoped Support Center changes.

No DB, secrets, Git index, branch, or working-tree cleanup operations are performed.
The candidate must be independently accepted before deployment.
"""
from pathlib import Path
import difflib
from datetime import datetime, timezone
import hashlib
import io
import json
import re
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / '.codex-artifacts/support-center-release-20261202'
OUT.mkdir(parents=True, exist_ok=True)


def git(*args):
    return subprocess.check_output(['git', '-C', str(ROOT), *args])


head = git('rev-parse', 'HEAD').decode().strip()
commit_time = datetime.fromtimestamp(int(git('show', '-s', '--format=%ct', head)), timezone.utc).timetuple()[:6]


def base(path):
    try:
        return git('show', f'{head}:{path}').decode('utf-8').replace('\r\n', '\n')
    except subprocess.CalledProcessError:
        return ''


integrations = [
    'admin-panel/src/app/resources.ts', 'admin-panel/src/app/routes.tsx',
    'admin-panel/src/layouts/admin/sider.tsx',
    'admin-panel/src/pages/china-warehouse/components/ReconcilePackageModal.tsx',
    'admin-panel/src/pages/vietnam-warehouse/components/PackageErrorDetailModal.tsx',
    'customer-web/src/api/customerPortal.js', 'customer-web/src/config/customerPortal.js',
    'customer-web/src/pages/customer/CustomerPortalPage.jsx',
    'customer-web/src/pages/customer/RealPurchasePages.jsx',
    'logistics-backend/app/Providers/AppServiceProvider.php',
    'logistics-backend/routes/api.php', 'logistics-backend/routes/web.php',
    'logistics-backend/app/Models/PaymentVoucher.php',
    'logistics-backend/app/Services/Payments/PaymentVoucherService.php',
    'logistics-backend/app/Services/Payments/SepayWebhookService.php',
    'logistics-backend/tests/Feature/CustomerFinanceSepayTest.php',
]
new_files = [
    'logistics-backend/app/Console/Commands/GrantSupportCenterPermissions.php',
    'logistics-backend/app/Http/Controllers/SupportCaseController.php',
    'logistics-backend/app/Observers/WarehouseSupportObserver.php',
    'logistics-backend/config/support_center.php',
    'logistics-backend/database/migrations/2026_12_02_000072_create_support_center.php',
    'logistics-backend/database/migrations/2026_12_02_000073_complete_support_center_links.php',
    'logistics-backend/scripts/support-center-test-schema.php',
    'logistics-backend/scripts/support-center-qa-fixture.php',
    'customer-web/src/pages/customer/RealSupportRequestsPage.jsx',
    'customer-web/src/pages/customer/RealSupportRequestsPage.test.jsx',
    'customer-web/src/pages/customer/support-center.css',
    'admin-panel/tests/supportCenter.test.tsx', 'admin-panel/tests/supportCenter.vitest.config.mjs',
]
new_files += [f'logistics-backend/app/Models/{name}.php' for name in ['SupportCase', 'CaseAction', 'CaseAttachment', 'CaseMessage', 'RefundRequest']]
new_files += [f'logistics-backend/tests/Feature/{name}.php' for name in ['SupportCenterTest', 'SupportCenterConcurrencyTest', 'SupportCancellationTest', 'SupportCancellationConcurrencyTest']]
new_files += ['logistics-backend/tests/Feature/SepayVoucherMysqlConcurrencyTest.php',
              'logistics-backend/tests/Feature/SepayConcurrencyAcceptanceTest.php',
              'logistics-backend/tests/Support/SepayConcurrencyWorker.php']
for directory in ['admin-panel/src/pages/support-center', 'logistics-backend/app/Services/Support']:
    new_files += [p.relative_to(ROOT).as_posix() for p in (ROOT / directory).rglob('*') if p.is_file()]

entries, patches, contents = [], [], {}
for path in sorted(set(integrations + new_files)):
    old = base(path) if path in integrations else ''
    current = (ROOT / path).read_text(encoding='utf-8').replace('\r\n', '\n')
    selected = current
    selection = 'Support Center file/integration only'
    if path.endswith('/routes/api.php'):
        # Both modules were added in the same Git hunk. Select only Support Center.
        start = current.index("    Route::prefix('support-cases')")
        end = current.index("    Route::prefix('shipping-rate-workspace')", start)
        anchor = "Route::middleware(['auth:api', 'throttle:60,1'])->group(function () {\n"
        assert old.count(anchor) == 1
        selected = old.replace(anchor, anchor + current[start:end], 1)
        selection = 'Only support-cases route block; excludes shipping-rate-workspace'
    if path.endswith('/Payments/PaymentVoucherService.php'):
        selected = old
        for pattern in [r'    public function recalculateVoucherStatus\(.*?(?=    private function syncOrderDepositSnapshot)',
                        r'    public function createDepositVoucher\(.*?(?=    public function confirmDepositPayment)',
                        r'    public function confirmDepositPayment\(.*?(?=    public function create\()']:
            new_method = re.search(pattern, current, re.S).group()
            selected, count = re.subn(pattern, lambda _: new_method, selected, flags=re.S)
            assert count == 1
        selection = 'SC-ACCEPT-01 recalculate guard + SC-REG-02 customer lock at deposit create/confirm; excludes unrelated manual-bank hunks'
    if path.endswith('/Payments/SepayWebhookService.php'):
        selected = old
        marker = 'use App\\Models\\GhnStagingDispatch;\n'
        assert selected.count(marker) == 1
        selected = selected.replace(marker, marker + 'use App\\Models\\PaymentVoucher;\n', 1)
        for pattern in [r'    public function ingest\(.*?(?=    public function processEvent)',
                        r'    private function receive\(.*?(?=    private function recordProcessingFailure)']:
            method = re.search(pattern, current, re.S).group()
            selected, count = re.subn(pattern, lambda _: method, selected, flags=re.S)
            assert count == 1
        selection = 'SC-REG-02 only: PaymentVoucher import + ingest duplicate classification + receive gap-lock/retry fix; excludes unrelated account/reference hardening'
    if path.endswith('/tests/Feature/CustomerFinanceSepayTest.php'):
        pattern = r'    public function test_invalid_signature_and_expired_timestamp_are_rejected_without_persistence\(.*?(?=    public function test_unverified_payment_account_cannot_issue_real_qr)'
        method = re.search(pattern, current, re.S).group()
        selected, count = re.subn(pattern, lambda _: method, old, flags=re.S)
        assert count == 1
        selection = 'Only signature/expired-timestamp no-persistence test: compare before/after count on shared QA; excludes all pending shipping/SePay feature tests'
    changes = ''.join(difflib.unified_diff(old.splitlines(True), selected.splitlines(True), fromfile=f'a/{path}' if old else '/dev/null', tofile=f'b/{path}'))
    patches.append(f'diff --git a/{path} b/{path}\n' + ('new file mode 100644\n' if not old else '') + changes)
    contents[path] = selected.encode('utf-8')
    entries.append({'path': path, 'selection': selection,
                    'candidate_sha256': hashlib.sha256(contents[path]).hexdigest(),
                    'working_tree_sha256': hashlib.sha256((ROOT / path).read_bytes()).hexdigest(),
                    'source_base_sha256': hashlib.sha256(old.encode()).hexdigest() if old else None})

patch = ''.join(patches).encode('utf-8')
(OUT / 'support-center.patch').write_bytes(patch)
# Package is reconstructible without copying any other dirty working-tree file.
archive = git('archive', '--format=zip', head)
with zipfile.ZipFile(io.BytesIO(archive)) as original:
    with zipfile.ZipFile(OUT / 'source-candidate.zip', 'w', zipfile.ZIP_DEFLATED) as candidate:
        for info in original.infolist():
            if not info.is_dir() and info.filename not in contents:
                candidate.writestr(info, original.read(info))
        for path, data in contents.items():
            info = zipfile.ZipInfo(path, date_time=commit_time)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o100644 << 16
            candidate.writestr(info, data)

dependencies = ['logistics-backend/composer.json', 'logistics-backend/composer.lock',
                'admin-panel/package.json', 'admin-panel/package-lock.json',
                'customer-web/package.json', 'customer-web/package-lock.json',
                'logistics-backend/app/Services/Payments/CustomerFinanceService.php',
                'logistics-backend/app/Services/Payments/SepayWebhookService.php',
                'logistics-backend/app/Services/Reports/RevenueReportService.php',
                'logistics-backend/app/Services/Auth/PermissionService.php',
                'logistics-backend/app/Models/Order.php',
                'logistics-backend/app/Models/PaymentTransaction.php']
dependencies += ['logistics-backend/app/Models/CustomerPaymentIntent.php',
                 'logistics-backend/app/Models/SepayWebhookEvent.php',
                 'logistics-backend/app/Models/CustomerBalanceLedger.php',
                 'logistics-backend/app/Services/Payments/CustomerNotificationService.php',
                 'logistics-backend/app/Services/Payments/CustomerLedgerService.php',
                 'logistics-backend/config/sepay.php',
                 'logistics-backend/database/migrations/2026_11_23_000049_create_customer_finance_sepay_domain.php',
                 'logistics-backend/database/migrations/2026_11_23_000050_harden_sepay_webhook_events.php',
                 'logistics-backend/database/migrations/2026_11_26_000053_add_deposit_payment_automation_domain.php']
manifest = {'source_commit': head, 'approval': 'NOT APPROVED FOR DEPLOYMENT',
            'schema': 'Only 000072 and 000073; no new migration for SC-ACCEPT-01 or SC-REG-02; SePay requires existing 000049/000050/000053 baseline',
            'patch_sha256': hashlib.sha256(patch).hexdigest(),
            'source_zip_sha256': hashlib.sha256((OUT / 'source-candidate.zip').read_bytes()).hexdigest(),
            'files': entries,
            'dependencies': [{'path': p, 'base_sha256': hashlib.sha256(base(p).encode()).hexdigest(),
                              'working_tree_sha256': hashlib.sha256((ROOT / p).read_bytes()).hexdigest(),
                              'different_from_base': base(p) != (ROOT / p).read_text(encoding='utf-8')}
                             for p in dependencies],
            'validation_limit': 'Working-tree QA includes other pending modules. Reconstructed candidate requires independent QA; do not infer release approval from working-tree tests.'}
(OUT / 'manifest.json').write_text(json.dumps(manifest, indent=2, ensure_ascii=False), encoding='utf-8')
print(json.dumps({'source_commit': head, 'scoped_files': len(entries), 'output': str(OUT), 'patch_sha256': manifest['patch_sha256']}, indent=2))
