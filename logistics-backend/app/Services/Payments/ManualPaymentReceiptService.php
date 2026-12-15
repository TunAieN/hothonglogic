<?php

namespace App\Services\Payments;

use App\Exceptions\ManualPaymentException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Manual staff receipts only. Provider/wallet idempotency remains independent. */
final class ManualPaymentReceiptService
{
    public function confirm(int|string $voucherId, array $input, callable $write): PaymentVoucher
    {
        if (! Schema::hasColumn('payment_transactions', 'manual_idempotency_key')) {
            throw new ManualPaymentException('Chưa cài schema chống thu trùng. Cần triển khai migration trước khi thu thủ công.', 503);
        }
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        // Old bank clients already supply a durable external receipt identity.
        // Cash has no such identity: old cash clients must upgrade before writing.
        $legacyBankKey = $key === '' && ($input['payment_method'] ?? '') === 'bank_transfer'
            && trim((string) ($input['bank_transaction_code'] ?? '')) !== '';
        if ($legacyBankKey
            && trim((string) ($input['bank_transaction_code'] ?? '')) !== '') {
            $key = hash('sha256', 'legacy-manual-bank:'.trim($input['bank_transaction_code']));
        }
        if (! preg_match('/\A[A-Za-z0-9_-]{16,64}\z/D', $key)) {
            throw new ManualPaymentException('Thiếu mã yêu cầu thu tiền hợp lệ. Vui lòng cập nhật giao diện; không gửi lại bằng mã mới khi chưa rõ kết quả.');
        }
        $payload = ['voucher_id' => (string) $voucherId];
        $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($amount === false || ! is_finite($amount) || $amount <= 0) {
            throw new ManualPaymentException('Số tiền nhận phải lớn hơn 0.');
        }
        if (abs($amount - round($amount, 2)) > 0.000001) {
            throw new ManualPaymentException('Số tiền chỉ được có tối đa hai chữ số thập phân.');
        }
        $payload['amount'] = number_format($amount, 2, '.', '');
        foreach (['payment_method', 'bank_name', 'bank_transaction_code', 'received_at', 'note', 'proof_image_path'] as $field) {
            $payload[$field] = trim((string) ($input[$field] ?? ''));
        }
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $input['manual_idempotency_key'] = $key;
        $input['manual_request_hash'] = $hash;
        if (! in_array($input['payment_method'] ?? null, ['cash', 'bank_transfer'], true)) {
            throw new ManualPaymentException('Phương thức thanh toán không hợp lệ.');
        }
        $replay = function (PaymentTransaction $receipt) use ($voucherId, $hash, $legacyBankKey): PaymentVoucher {
            if ((string) $receipt->confirmed_by !== (string) Auth::id()) {
                throw new ManualPaymentException('Yêu cầu thu tiền thuộc nhân viên khác.', 403);
            }
            if ((string) $receipt->payment_voucher_id !== (string) $voucherId
                || ! hash_equals((string) $receipt->manual_request_hash, $hash)
                || $receipt->status !== PaymentTransaction::STATUS_CONFIRMED) {
                throw new ManualPaymentException(($legacyBankKey ? 'Mã giao dịch ngân hàng đã tồn tại. ' : '').'Mã yêu cầu đã được sử dụng với phiếu hoặc nội dung khác. Hãy đối soát giao dịch trước khi lập lần thu mới.', 409);
            }

            return $receipt->voucher()->with(['transactions', 'invoice', 'items', 'customer'])->firstOrFail();
        };
        // Resolve before BEGIN. A consistent read before waiting for the mutex
        // would pin an old MySQL REPEATABLE READ snapshot for later SUM queries.
        $snapshot = PaymentVoucher::query()->findOrFail($voucherId);
        try {
            return DB::transaction(function () use ($voucherId, $key, $input, $write, $replay, $snapshot) {
                Customer::query()->lockForUpdate()->findOrFail($snapshot->customer_id);
                if ($snapshot->voucher_type === 'deposit' && $snapshot->order_id) {
                    Order::query()->lockForUpdate()->findOrFail($snapshot->order_id);
                }
                $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($voucherId);
                if ((string) $voucher->customer_id !== (string) $snapshot->customer_id) {
                    throw new ManualPaymentException('Khách hàng của phiếu đã thay đổi. Vui lòng tải lại.', 409);
                }
                $receipt = PaymentTransaction::query()->where('manual_idempotency_key', $key)->lockForUpdate()->first();
                if ($receipt) {
                    return $replay($receipt);
                }

                return $write($input);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // Cross-customer contenders do not share a customer row lock. The
            // unique index arbitrates them; read only after rollback completed.
            $receipt = PaymentTransaction::query()->where('manual_idempotency_key', $key)->first();
            if ($receipt) {
                return $replay($receipt);
            }
            throw $exception;
        } catch (HttpExceptionInterface $exception) {
            throw new ManualPaymentException($exception->getMessage(), $exception->getStatusCode());
        }
    }
}
