<?php

namespace App\Services\Finance;

use Illuminate\Support\Facades\Schema;

final class FinancialSchema
{
    public static function installed(): bool
    {
        // App-scoped cache: no repeated information_schema reads per voucher,
        // and no static cache leaking between isolated test applications.
        $key = 'purchase-finance.schema-installed';
        if (! app()->bound($key)) {
            $available = Schema::hasColumn('payment_vouchers', 'financial_version');
            foreach (['financial_adjustments', 'financial_adjustment_items', 'financial_adjustment_applications', 'payment_allocations', 'refund_allocations', 'purchase_execution_items', 'financial_action_receipts'] as $table) {
                $available = $available && Schema::hasTable($table);
            }
            app()->instance($key, $available);
        }

        return app($key);
    }

    public static function enrollmentEnabled(): bool
    {
        if (! config('financial_adjustments.enabled')) {
            return false;
        }
        abort_unless(self::installed(), 503, 'Chưa cài đủ cấu trúc điều chỉnh và phân bổ tài chính.');

        return true;
    }
}
