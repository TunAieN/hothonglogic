<?php

use App\Models\CustomerPaymentIntent;
use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Payments\PaymentVoucherService;
use App\Services\Payments\SepayWebhookService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Standalone worker: every connection is checked before any fixture write.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
$db = DB::getFacadeRoot();
$identity = $db->selectOne('SELECT DATABASE() db, @@port port, CURRENT_USER() account, CONNECTION_ID() connection_id');
if ($identity->db !== 'logistics_system_test' || (int) $identity->port !== 3311 || $identity->account !== 'viettrung_qa_runner@127.0.0.1') {
    throw new RuntimeException('Unsafe SePay worker connection.');
}
$input = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
// Controlled baseline-only probe; never used by production or acceptance runs.
if ($input['legacy_alias'] ?? false) {
    class_alias(PaymentVoucher::class, 'App\\Services\\Payments\\PaymentVoucher');
}
$intent = CustomerPaymentIntent::findOrFail($input['intent_id']);
$account = $intent->paymentAccount;
config(['business.writes_enabled' => true, 'business.financial_writes_enabled' => true,
    'sepay.enabled' => true, 'sepay.direct_voucher_payment_enabled' => true,
    'sepay.deposit_auto_confirmation_enabled' => true,
    'sepay.verified_accounts' => [['enabled' => true, 'payment_account_id' => $account->id,
        'sepay_account_id' => 'qa-only', 'bank_code' => 'MB', 'account_number' => $account->account_number]]]);
Auth::loginUsingId($input['user_id']);
$trace = [];
$barrierUsed = false;
$retryFailures = 0;
$receiveLookups = 0;
$mode = $input['mode'];
$wait = static function (string $path): void {
    $deadline = microtime(true) + 12;
    while (! is_file($path)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('SePay barrier timeout.');
        }
        usleep(10000);
    }
};
DB::listen(function ($query) use (&$trace, &$barrierUsed, &$retryFailures, &$receiveLookups, $input, $wait, $mode) {
    $sql = strtolower($query->sql);
    if (count($trace) < 24 && (str_contains($sql, 'sepay_webhook_events') || str_contains($sql, 'for update'))) {
        $trace[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    }
    if ($input['deposit_lock_probe'] ?? false) {
        $matched = $mode === 'deposit'
            ? str_contains($sql, 'from `orders`') && ($query->bindings[0] ?? null) === $input['order_id']
            : str_contains($sql, 'from `payment_vouchers`') && ($query->bindings[0] ?? null) === $input['voucher_id'];
        if (! $barrierUsed && $matched && str_contains($sql, 'for update')) {
            $barrierUsed = true;
            file_put_contents($input['query_ready'], 'ready');
            $wait($input['query_gate']);
        }

        return;
    }
    if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'sepay_webhook_events')
        || ! str_contains($sql, 'provider_transaction_id') || ($query->bindings[0] ?? null) !== $input['provider_id']) {
        return;
    }
    if (DB::transactionLevel() > 0) {
        $receiveLookups++;
    }
    if ($mode === 'exhaust_retry' && $retryFailures < 3) {
        $retryFailures++;
        $error = new PDOException('Deadlock found when trying to get lock; QA bounded-retry injection', 40001);
        $error->errorInfo = ['40001', 1213, 'QA bounded-retry injection'];
        throw $error;
    }
    if ($barrierUsed || ! $input['query_barrier']) {
        return;
    }
    $barrierUsed = true;
    if ($input['actual_deadlock']) {
        DB::select('SELECT id FROM customers WHERE id=? FOR UPDATE', [$input['first_lock']]);
    }
    file_put_contents($input['query_ready'], 'ready');
    $wait($input['query_gate']);
    if ($input['actual_deadlock']) {
        DB::select('SELECT id FROM customers WHERE id=? FOR UPDATE', [$input['second_lock']]);
    }
});
$technicalFailed = false;
if ($mode === 'technical_retry') {
    Invoice::creating(function () use (&$technicalFailed) {
        if (! $technicalFailed) {
            $technicalFailed = true;
            throw new RuntimeException('QA one-shot failure after payment transaction, before invoice.');
        }
    });
}
$result = ['identity' => $identity, 'mode' => $mode,
    'source' => (new ReflectionClass(SepayWebhookService::class))->getFileName()];
$result['source_sha256'] = hash_file('sha256', $result['source']);
$result['legacy_alias_probe'] = (bool) ($input['legacy_alias'] ?? false);
file_put_contents($input['start_ready'], 'ready');
$wait($input['start_gate']);
try {
    $service = app(SepayWebhookService::class);
    if ($mode === 'wallet') {
        $serviceResult = app(CustomerFinanceService::class)->payVoucherFromWallet($intent->customer_id, $input['voucher_id'], $input['provider_id']);
        $result['status'] = $serviceResult->status;
    } elseif ($mode === 'deposit') {
        app(PaymentVoucherService::class)->confirmDepositPayment($input['order_id'], ['amount_vnd' => 100000, 'transaction_code' => $input['provider_id'], 'payment_method' => 'cash']);
        $result['status'] = 'deposit_confirmed';
    } elseif ($mode === 'deposit_prepare') {
        $prepared = app(PaymentVoucherService::class)->createDepositVoucher($input['order_id'], null, false);
        $result['status'] = $prepared->status;
    } else {
        $payload = ['id' => $input['provider_id'], 'gateway' => 'MB', 'accountNumber' => $account->account_number,
            'code' => $intent->reference, 'transferAmount' => $input['amount'], 'transferType' => 'in'];
        try {
            $event = $service->ingest($payload, json_encode($payload));
        } catch (Throwable $e) {
            if ($mode !== 'exhaust_retry') {
                throw $e;
            }
            $result['exhaustion'] = ['attempts' => $retryFailures, 'exception' => get_class($e), 'code' => $e->getCode()];
            $event = $service->ingest($payload, json_encode($payload));
        }
        if ($mode === 'technical_retry' && $event->status === 'retryable_failed') {
            $result['before_retry'] = ['event_status' => $event->status,
                'voucher_status' => PaymentVoucher::findOrFail($input['voucher_id'])->status,
                'transactions' => PaymentTransaction::where('payment_voucher_id', $input['voucher_id'])->count()];
            $event = $service->processEvent($event->id, true);
        }
        if ($mode === 'repeat') {
            for ($i = 0; $i < 9; $i++) {
                $event = $service->ingest($payload, json_encode($payload));
            }
        }
        $result['status'] = $event->status;
        $result['reason'] = $event->reconciliation_reason;
        $result['attempt_count'] = $event->attempt_count;
    }
} catch (HttpException $e) {
    $result['business_rejected'] = $e->getStatusCode();
} catch (Throwable $e) {
    $result['error'] = ['type' => get_class($e), 'code' => $e->getCode(), 'message' => $e->getMessage()];
}
$result['trace'] = $trace;
$result['technical_failure_injected'] = $technicalFailed;
$result['query_barrier_reached'] = $barrierUsed;
$result['receive_transaction_attempts'] = $receiveLookups;
file_put_contents($input['result'], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode(['status' => $result['status'] ?? null, 'error' => isset($result['error'])]);
