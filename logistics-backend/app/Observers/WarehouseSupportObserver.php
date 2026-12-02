<?php

namespace App\Observers;

use App\Models\CnPackage;
use App\Models\VnBatchReceipt;
use App\Models\VnPackage;
use App\Services\Support\WarehouseCaseService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Schema;

class WarehouseSupportObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(CnPackage|VnPackage|VnBatchReceipt $package): void
    {
        if (! config('business.writes_enabled') || ! Schema::hasTable('support_cases')) {
            return;
        }
        try {
            if ($package instanceof VnBatchReceipt) {
                if (Schema::hasColumn('support_cases', 'vn_batch_receipt_id')) {
                    app(WarehouseCaseService::class)->syncReceipt($package->id);
                }
            } else {
                app(WarehouseCaseService::class)->sync($package instanceof CnPackage ? 'cn_warehouse' : 'vn_warehouse', $package->id);
                if ($package instanceof VnPackage && $package->vn_batch_receipt_id && Schema::hasColumn('support_cases', 'vn_batch_receipt_id')) {
                    app(WarehouseCaseService::class)->syncReceipt($package->vn_batch_receipt_id);
                }
            }
        } catch (\Throwable $error) {
            // The committed warehouse operation remains authoritative; staff can retry linking from the source modal.
            report($error);
        }
    }
}
