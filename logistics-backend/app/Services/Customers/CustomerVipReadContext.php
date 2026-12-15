<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Models\VipTier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/** Read-only catalog for one request, never a cross-request policy or balance cache. */
class CustomerVipReadContext
{
    private ?bool $hasTable = null;

    /** @var array<string, Collection<int, VipTier>> */
    private array $catalogs = [];

    public function available(): bool
    {
        return $this->hasTable ??= Schema::hasTable('vip_tiers');
    }

    public function currentTier(Customer $customer): ?VipTier
    {
        // Respect a caller's explicitly loaded relation, including an explicit null.
        if ($customer->relationLoaded('vipTier')) {
            return $customer->getRelation('vipTier');
        }

        $id = $customer->getAttribute('vip_tier_id');
        $tier = $id === null ? null : $this->catalog($customer->getConnectionName())->firstWhere('id', $id);
        $customer->setRelation('vipTier', $tier);

        return $tier;
    }

    public function nextTier(Customer $customer): ?VipTier
    {
        if (! $this->available()) {
            return null;
        }
        $current = $this->currentTier($customer);
        if (! $current) {
            return null;
        }

        // Match the old query: next uses the default VipTier connection, active only,
        // and priority strictly greater than the current tier (not minimum spend).
        return $this->catalog()->first(fn (VipTier $tier) => $tier->is_active && $tier->priority > $current->priority);
    }

    public function invalidate(): void
    {
        $this->hasTable = null;
        $this->catalogs = [];
    }

    private function catalog(?string $connection = null): Collection
    {
        $model = new VipTier;
        if ($connection !== null) {
            $model->setConnection($connection);
        }
        $key = $model->getConnection()->getName();

        // Include inactive tiers so resolving a current inactive tier remains identical.
        // The next-tier search above still filters active tiers exactly as before.
        return $this->catalogs[$key] ??= $model->newQuery()->orderBy('priority')->get();
    }
}
