<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Services\Payments\CustomerNotificationService;

final class ConsignmentNotifications
{
    public function send(Order $order, string $event, string $title, string $body, array $metadata = []): void
    {
        $consignment = $order->service_order_kind === 'consignment';
        if ($consignment && ConsignmentPilot::financeHeld($order)) return;
        if (! $consignment && ! str_starts_with($event, 'service-completed:')) return;
        app(CustomerNotificationService::class)->create(['customer_id' => $order->customer_id, 'order_id' => $order->id,
            'type' => $consignment ? 'consignment_update' : 'vas_completed', 'title' => $title, 'body' => $body,
            'action_url' => $consignment ? '/tai-khoan/ky-gui?order='.$order->id : '/tai-khoan/don-mua-ho/'.$order->id,
            'idempotency_key' => ($consignment ? 'consignment:' : 'vas:').$order->id.':'.$event, 'metadata' => $metadata]);
    }
}
