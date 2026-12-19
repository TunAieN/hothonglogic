<?php

namespace App\Models;

use App\Services\Shipping\ParcelDimensions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CnPackage extends Model
{
    protected static function booted(): void
    {
        static::saving(function (self $package) {
            if ($package->received_at && (! $package->exists || $package->isDirty(['received_at', 'weight', ...ParcelDimensions::AXES]))) {
                $measurements = $package->only(['weight', ...ParcelDimensions::AXES]);
                ParcelDimensions::validateReceiving($measurements);
                $cm3 = ParcelDimensions::cubicCentimetres($measurements);
                $package->volume = round($cm3 / 1_000_000, 4);
                $package->volumetric_weight = round($cm3 / 6000, 2);
                $package->chargeable_weight = round(max($package->weight, $cm3 / 6000), 2);
            }
            if (! $package->exists || $package->isDirty(['order_id', 'order_tracking_id', 'warehouse_id', 'tracking_number', 'weight', 'actual_length', 'actual_width', 'actual_height', 'volume', 'volumetric_weight', 'chargeable_weight', 'cross_border_service_id', 'service_snapshot'])) {
                \App\Services\Orders\ConsignmentScope::assertUnfunded($package->order_id ? (int) $package->order_id : null);
                if ($package->exists && $package->getOriginal('order_id')) \App\Services\Orders\ConsignmentScope::assertUnfunded((int) $package->getOriginal('order_id'));
            }
        });
        static::deleting(fn (self $package) => \App\Services\Orders\ConsignmentScope::assertPackageMutable($package->id));
    }

    protected $fillable = [
        'warehouse_id',
        'order_id',
        'order_tracking_id',
        'receiver_name',
        'receiver_user_id',
        'tracking_number',
        'declared_value',
        'carrier',
        'weight',
        'actual_length',
        'actual_width',
        'actual_height',
        'volume',
        'volumetric_weight',
        'chargeable_weight',
        'note',
        'status',
        'package_condition',
        'created_by',
        'received_at',
    ];

    protected $casts = [
        'service_locked_at' => 'datetime',
        'service_snapshot' => 'array',
        'declared_value' => 'float',
        'weight' => 'float',
        'actual_length' => 'float',
        'actual_width' => 'float',
        'actual_height' => 'float',
        'volume' => 'float',
        'volumetric_weight' => 'float',
        'chargeable_weight' => 'float',
        'received_at' => 'datetime',
    ];

    public function crossBorderService(): BelongsTo
    {
        return $this->belongsTo(CrossBorderService::class);
    }

    public function crossBorderRouteId(): ?int
    {
        return $this->service_snapshot['route_id'] ?? null;
    }

    public function partnerCostAllocations(): HasMany
    {
        return $this->hasMany(PartnerBatchCostAllocation::class, 'cn_package_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(CnWarehouse::class, 'warehouse_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function orderTracking()
    {
        return $this->belongsTo(OrderTracking::class, 'order_tracking_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'receiver_user_id');
    }

    public function batchPackages()
    {
        return $this->hasMany(CnBatchPackage::class, 'cn_package_id');
    }

    public function currentBatchPackage()
    {
        return $this->hasOne(CnBatchPackage::class, 'cn_package_id');
    }

    public function batches()
    {
        return $this->belongsToMany(CnBatch::class, 'cn_batch_packages', 'cn_package_id', 'cn_batch_id')
            ->withTimestamps();
    }

    public function packageItems()
    {
        return $this->hasMany(CnPackageItem::class, 'cn_package_id');
    }

    public function vnPackages()
    {
        return $this->hasMany(VnPackage::class, 'cn_package_id');
    }
}
