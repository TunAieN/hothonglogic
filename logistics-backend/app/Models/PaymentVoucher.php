<?php

namespace App\Models;

use App\Domain\Payments\Enums\PaymentVoucherStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class PaymentVoucher extends Model
{
    public function isDeposit(): bool
    {
        return in_array($this->voucher_type, ['deposit', 'shipping_deposit'], true);
    }

    protected static function booted(): void
    {
        static::updating(function (self $voucher) {
            if (! $voucher->getOriginal('financial_version')) return;
            abort_if($voucher->isDirty(['customer_id', 'order_id', 'voucher_type', 'subtotal', 'discount_amount', 'total_amount', 'financial_snapshot', 'financial_version']), 409,
                'Phiếu đã có snapshot tài chính không được sửa nghĩa vụ gốc. Dùng chứng từ điều chỉnh được duyệt.');
        });
        static::deleting(fn (self $voucher) => abort_if((bool) $voucher->financial_version, 409, 'Không xóa phiếu có lịch sử phân bổ tài chính.'));
    }

    public const STATUS_DRAFT = PaymentVoucherStatus::DRAFT->value;

    public const STATUS_WAITING_PAYMENT = PaymentVoucherStatus::WAITING_PAYMENT->value;

    public const STATUS_PARTIAL_PAID = PaymentVoucherStatus::PARTIAL_PAID->value;

    public const STATUS_PAID = PaymentVoucherStatus::PAID->value;

    public const STATUS_CANCELLED = PaymentVoucherStatus::CANCELLED->value;

    public const REMAINING_VND_SQL = 'ROUND(payment_vouchers.total_amount) - ROUND(payment_vouchers.paid_amount)';

    public static function remainingSql(string $table = 'payment_vouchers'): string
    {
        if (! preg_match('/\A[a-z_]+\z/D', $table)) throw new \InvalidArgumentException('Invalid internal table alias');
        $legacy='ROUND('.$table.'.total_amount) - ROUND('.$table.'.paid_amount)';
        if (! \App\Services\Finance\FinancialSchema::installed()) return $legacy;
        return 'COALESCE(JSON_EXTRACT('.$table.'.financial_position, \'$.remaining_vnd\'), ('.$legacy.'))';
    }

    public static function netPayableSql(string $table = 'payment_vouchers'): string
    {
        return self::projectionSql($table,'net_payable_vnd','total_amount');
    }

    public static function netPaidSql(string $table = 'payment_vouchers'): string
    {
        return self::projectionSql($table,'net_paid_vnd','paid_amount');
    }

    public static function netObligationSql(string $table = 'payment_vouchers'): string
    {
        if(!preg_match('/\A[a-z_]+\z/D',$table))throw new \InvalidArgumentException('Invalid internal table alias');
        if(!\App\Services\Finance\FinancialSchema::installed())return $table.'.total_amount';
        return "CASE WHEN $table.voucher_type IN ('deposit','shipping_deposit') THEN ".self::netPayableSql($table).' ELSE '.self::projectionSql($table,'net_obligation_vnd','total_amount').' END';
    }

    public static function settledSql(string $table = 'payment_vouchers'): string
    {
        return self::projectionSql($table,'settled_vnd','paid_amount');
    }

    private static function projectionSql(string $table, string $key, string $fallback): string
    {
        if(!preg_match('/\A[a-z_]+\z/D',$table))throw new \InvalidArgumentException('Invalid internal table alias');
        if(!\App\Services\Finance\FinancialSchema::installed())return $table.'.'.$fallback;
        return "COALESCE(JSON_EXTRACT($table.financial_position, '$.$key'), $table.$fallback)";
    }

    public const ACTIVE_STATUSES = [
        PaymentVoucherStatus::DRAFT->value,
        PaymentVoucherStatus::WAITING_PAYMENT->value,
        PaymentVoucherStatus::PARTIAL_PAID->value,
    ];

    protected $fillable = [
        'voucher_code',
        'request_uuid',
        'voucher_type',
        'customer_id',
        'order_id',
        'vn_warehouse_id',
        'created_by',
        'payment_method_expected',
        'payment_account_id',
        'bank_name_snapshot',
        'bank_code_snapshot',
        'bank_account_number_snapshot',
        'bank_account_holder_snapshot',
        'bank_branch_name_snapshot',
        'exchange_rate',
        'currency',
        'transfer_content',
        'status',
        'subtotal',
        'discount_amount',
        'total_amount',
        'paid_amount',
        'note',
        'cancelled_reason',
        'cancelled_by',
        'cancelled_at',
        'expires_at',
    ];

    protected $casts = [
        'financial_version' => 'integer',
        'financial_snapshot' => 'array',
        'financial_position' => 'array',
        'exchange_rate' => 'decimal:4',
        'total_amount' => 'float',
        'paid_amount' => 'float',
        'subtotal' => 'float',
        'discount_amount' => 'float',
        'cancelled_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function getBaseAmountCnyAttribute(mixed $legacyValue): float
    {
        $metadataValue = $this->compatibilityMetadataValue('amount_cny');

        return (float) ($metadataValue ?? $legacyValue ?? 0);
    }

    public function getBaseAmountVndAttribute(mixed $legacyValue): int
    {
        $items = $this->compatibilityItems();
        $orderAmount = $items->where('item_type', 'order_amount')->sum('amount');
        $metadataValue = $this->compatibilityMetadataValue('base_amount_vnd');

        return (int) round((float) ($orderAmount ?: $metadataValue ?? $legacyValue ?? 0));
    }

    public function getDepositPercentAttribute(mixed $legacyValue): ?float
    {
        $value = $this->compatibilityMetadataValue('deposit_percent') ?? $legacyValue;

        return $value === null ? null : (float) $value;
    }

    public function getDepositAppliedAttribute(mixed $legacyValue): float
    {
        return $this->adjustmentAmount(PaymentVoucherItem::TYPE_DEPOSIT_APPLIED, $legacyValue);
    }

    public function getCustomerCreditAppliedAttribute(mixed $legacyValue): float
    {
        return $this->adjustmentAmount(PaymentVoucherItem::TYPE_CUSTOMER_CREDIT, $legacyValue);
    }

    public function getRemainingAmountAttribute(mixed $legacyValue): float
    {
        if ($this->isDeposit() && ($this->status === self::STATUS_CANCELLED || $this->cancelled_at)) {
            return 0;
        }

        if ($this->financial_version && is_array($this->financial_position)) {
            return (float) $this->financial_position['remaining_vnd'];
        }
        return (float) max(0, (int) round((float) $this->total_amount) - (int) round((float) $this->paid_amount));
    }

    public function getPaymentMethodAttribute(mixed $legacyValue): ?string
    {
        $transaction = $this->confirmedTransactionsForCompatibility()->sortByDesc('id')->first();

        return $transaction?->payment_method ?? $legacyValue ?? $this->payment_method_expected;
    }

    public function getPaidAtAttribute(mixed $legacyValue): mixed
    {
        if ($this->status !== self::STATUS_PAID) {
            return null;
        }

        return $this->confirmedTransactionsForCompatibility()->max('received_at') ?? $legacyValue;
    }

    public function componentSubtotal(): int
    {
        return (int) round((float) $this->compatibilityItems()
            ->reject(fn (PaymentVoucherItem $item) => in_array($item->item_type, PaymentVoucherItem::ADJUSTMENT_TYPES, true))
            ->sum('amount'));
    }

    public function itemDiscountTotal(): int
    {
        return (int) round(abs((float) $this->compatibilityItems()
            ->whereIn('item_type', PaymentVoucherItem::ADJUSTMENT_TYPES)
            ->sum('amount')));
    }

    private function adjustmentAmount(string $type, mixed $legacyValue): float
    {
        $items = $this->compatibilityItems()->where('item_type', $type);
        if ($items->isEmpty()) {
            return (float) round((float) ($legacyValue ?? 0));
        }

        return (float) round(abs((float) $items->sum('amount')));
    }

    private function compatibilityMetadataValue(string $key): mixed
    {
        foreach ($this->compatibilityItems() as $item) {
            $metadata = is_array($item->metadata) ? $item->metadata : [];
            if (array_key_exists($key, $metadata)) {
                return $metadata[$key];
            }
        }

        return null;
    }

    private function compatibilityItems(): Collection
    {
        return $this->relationLoaded('items') ? $this->items : $this->items()->get();
    }

    private function confirmedTransactionsForCompatibility(): Collection
    {
        $transactions = $this->relationLoaded('transactions') ? $this->transactions : $this->transactions()->get();

        return $transactions->where('status', PaymentTransaction::STATUS_CONFIRMED);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(VnWarehouse::class, 'vn_warehouse_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }

    public function packages()
    {
        return $this->hasMany(PaymentVoucherPackage::class);
    }

    public function items()
    {
        return $this->hasMany(PaymentVoucherItem::class);
    }

    public function deliveryRequest()
    {
        return $this->hasOne(DeliveryRequest::class);
    }

    public function collectionAuthorization()
    {
        return $this->hasOne(PaymentCollectionAuthorization::class);
    }

    public function transactions()
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class);
    }

    public function paymentIntents()
    {
        return $this->hasMany(CustomerPaymentIntent::class);
    }

    public function customerNotifications()
    {
        return $this->hasMany(CustomerNotification::class);
    }
}
