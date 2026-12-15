<?php

namespace App\Collections;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Collection;

/** Only prepare the appended order count when the collection is actually serialized. */
class CustomerCollection extends Collection
{
    public function toArray(): array
    {
        $missingCounts = $this->filter(function ($customer): bool {
            // groupBy returns a collection of collections; let those serialize themselves.
            if (! $customer instanceof Customer) return false;
            $attributes = $customer->getAttributes();
            $visible = $customer->getVisible();
            $serialized = (array_key_exists('orders_count', $attributes) || in_array('orders_count', $customer->getAppends(), true))
                && ! in_array('orders_count', $customer->getHidden(), true)
                && (! $visible || in_array('orders_count', $visible, true));

            return $serialized && (! array_key_exists('orders_count', $attributes) || $attributes['orders_count'] === null);
        });
        if ($missingCounts->isNotEmpty()) {
            $missingCounts->loadCount('orders');
        }

        return parent::toArray();
    }
}
