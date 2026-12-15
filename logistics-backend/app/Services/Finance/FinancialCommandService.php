<?php

namespace App\Services\Finance;

use App\Models\{Customer, FinancialActionReceipt, Order, User};
use App\Services\Auth\PermissionService;
use App\Support\BusinessWriteGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final class FinancialCommandService
{
    public function run(User $actor, int $customerId, array $orderIds, string $action, string $key, array $payload, callable $write): array
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        abort_unless(FinancialSchema::installed(), 503, 'Chưa cài cấu trúc điều chỉnh tài chính.');
        $permission = match ($action) {
            'adjustment.propose', 'adjustment.submit', 'adjustment.reversal_propose', 'refund.propose', 'refund.request_reversal' => 'propose',
            'adjustment.approve', 'adjustment.reversal_approve', 'refund.approve', 'refund.approve_reversal' => 'approve',
            'adjustment.reject', 'adjustment.cancel', 'refund.reject' => 'reject',
            'adjustment.post', 'adjustment.reversal_post', 'refund.execute', 'refund.reverse' => 'execute',
            'refund.review'=>'review', 'refund.reconcile'=>'reconcile',
            default => abort(422, 'Thao tác tài chính không hợp lệ.'),
        };
        app(PermissionService::class)->authorize($actor, 'support_cases.refund.'.$permission);
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D', $key), 422, 'Cần mã idempotency hợp lệ cho từng ý định tài chính.');
        $hash = self::hash(['action' => $action, 'customer_id' => $customerId, 'payload' => $payload]);
        $replay = function (FinancialActionReceipt $receipt) use ($actor, $customerId, $action, $hash): array {
            abort_unless((int) $receipt->actor_user_id === (int) $actor->id && (int) $receipt->customer_id === $customerId, 403, 'Yêu cầu tài chính thuộc người hoặc khách hàng khác.');
            abort_unless($receipt->action === $action && hash_equals($receipt->request_hash, $hash), 409, 'Mã yêu cầu đã dùng với nội dung hoặc thao tác khác.');

            return $receipt->response_snapshot;
        };
        try {
            return DB::transaction(function () use ($actor, $customerId, $orderIds, $action, $key, $hash, $write, $replay) {
                Customer::lockForUpdate()->findOrFail($customerId);
                $ids=array_values(array_unique(array_map('intval', $orderIds)));
                sort($ids, SORT_NUMERIC);
                $orders=Order::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                abort_unless($orders->count() === count($ids) && $orders->every(fn ($order) => (int) $order->customer_id === $customerId), 422, 'Đơn hàng không cùng khách hàng.');
                if ($receipt=FinancialActionReceipt::where('idempotency_key', $key)->lockForUpdate()->first()) {
                    return $replay($receipt);
                }
                $result=$write();
                FinancialActionReceipt::create(['idempotency_key' => $key, 'request_hash' => $hash, 'action' => $action,
                    'customer_id' => $customerId, 'actor_user_id' => $actor->id, 'adjustment_id' => $result['adjustment_id'] ?? null,
                    'refund_request_id' => $result['refund_request_id'] ?? null, 'response_snapshot' => $result, 'created_at' => now()]);

                return $result;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $receipt=FinancialActionReceipt::where('idempotency_key', $key)->first();
            if ($receipt) {
                return $replay($receipt);
            }
            throw $exception;
        }
    }

    public static function hash(array $payload): string
    {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return array_map($canonical, $value);
        };

        return hash('sha256', json_encode($canonical($payload), JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    }
}
