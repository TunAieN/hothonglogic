<?php

namespace App\Services\Customer;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Customer-only projection. Never serialize models, notes, payloads or audit diffs. */
class CustomerOrderJourney
{
    public function build(Order $order, Collection $packages, Collection $audits, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $events = [];
        $add = function ($model, string $type, string $category, string $title, string $field, array $extra = []) use (&$events, $order, $now) {
            $time = $model->{$field};
            $iso = $time ? CarbonImmutable::parse($time)->toISOString() : null;
            $flags = [];
            if (! $time) $flags[] = 'missing_time';
            if ($time && CarbonImmutable::parse($time)->greaterThan($now)) $flags[] = 'future_time';
            if ($time && $order->created_at && CarbonImmutable::parse($time)->lessThan($order->created_at)) $flags[] = 'before_order';
            $snapshot = $extra['snapshot'] ?? false;
            $events[] = [
                'id' => $model->getTable().':'.$model->getKey().':'.$type,
                'type' => $type, 'category' => $category, 'title' => $title,
                'occurred_at' => $iso, 'recorded_at' => $model->created_at ? CarbonImmutable::parse($model->created_at)->toISOString() : null,
                'updated_at' => $model->updated_at ? CarbonImmutable::parse($model->updated_at)->toISOString() : null, 'time_field' => $field,
                'time_kind' => in_array($field, ['created_at', 'updated_at']) ? 'recorded' : 'occurred',
                'snapshot' => $snapshot, 'important' => ! $snapshot,
                'verified' => ! $snapshot && ! $flags, 'flags' => $flags,
                'reference' => null, 'package_ids' => [], 'tracking_number' => null,
                ...$extra,
            ];
        };
        $add($order, 'created', 'order', 'Đã gửi yêu cầu mua hộ', $order->submitted_at ? 'submitted_at' : 'created_at', ['reference' => $order->order_code]);
        if ($order->updated_at && (! $order->created_at || ! $order->updated_at->equalTo($order->created_at))) {
            $add($order, 'order_snapshot', 'order', match ($order->status) {
                'cancelled' => 'Đơn hàng đang có trạng thái đã hủy', 'complaint' => 'Đơn hàng đang có khiếu nại',
                default => 'Thông tin đơn hàng được cập nhật',
            }, 'updated_at', ['snapshot' => true, 'important' => $order->status === 'complaint'
                || ($order->status === 'cancelled' && ! $audits->contains('action', 'customer_self_cancel'))]);
        }
        foreach ($audits as $audit) {
            $title = match ($audit->action) {
                'customer_self_cancel' => 'Đơn hàng đã được hủy',
                'purchase_checkout_updated' => 'Đã cập nhật lựa chọn giao nhận và thanh toán',
                'request_pickup_warehouse_confirmation' => 'Cần xác nhận lại địa điểm nhận hàng',
                default => null,
            };
            if ($title) $add($audit, $audit->action, 'order', $title, 'created_at', $audit->action === 'customer_self_cancel' ? [
                'description' => 'Bạn đã tự hủy đơn hàng trước khi quá trình mua hàng bắt đầu.',
                'actor_label' => 'Khách hàng', 'reason' => (string) ($audit->after_data['reason'] ?? ''),
                'reason_code' => (string) ($audit->after_data['reason_code'] ?? 'legacy'),
            ] : []);
        }
        $assignment = $order->relationLoaded('journeyAssignment') ? $order->getRelation('journeyAssignment') : null;
        $staffStatus = 'Chưa có mốc xác nhận nhân viên đã tiếp nhận yêu cầu.';
        if ($assignment) {
            $staffStatus = $assignment->accepted_at ? 'Đã có xác nhận nhân viên tiếp nhận yêu cầu.' : 'Đã phân công; đang chờ nhân viên tiếp nhận.';
            if ($assignment->accepted_at) {
                $add($assignment, 'order_received', 'order', 'Nhân viên đã tiếp nhận yêu cầu mua hộ', 'accepted_at');
                if ($assignment->accepted_at->greaterThan($now) || ($order->created_at && $assignment->accepted_at->lessThan($order->created_at))) $staffStatus = 'Có mốc tiếp nhận cần đối chiếu thời gian.';
            }
        }
        if ($order->relationLoaded('journeyRefundActions')) {
            foreach ($order->getRelation('journeyRefundActions') as $action) {
                if ($action->internal || $action->action !== 'refund_execute') continue;
                $add($action, 'refund_executed', 'payment', 'Đã ghi nhận thực hiện hoàn tiền', 'created_at', ['reference' => 'Yêu cầu hỗ trợ #'.$action->support_case_id]);
            }
        }
        foreach ($order->taobaoPurchaseOrders as $purchase) {
            if ($purchase->status !== 'confirmed' || (int) $purchase->order_id !== (int) $order->id) continue;
            $purchaseTrackings = $purchase->relationLoaded('trackings') ? $purchase->trackings->where('order_id', $order->id) : collect();
            $add($purchase, 'purchase_confirmed', 'purchase', 'Đã xác nhận mua hàng tại shop', 'purchased_at', [
                'reference' => $purchase->external_order_code ?: 'Đơn mua #'.$purchase->id,
                'shop' => $purchase->shop_name, 'quantity' => (int) $purchase->items->sum('quantity'),
                'package_ids' => $packages->whereIn('order_tracking_id', $purchaseTrackings->pluck('id'))->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'tracking_numbers' => $purchaseTrackings->pluck('tracking_number')->filter()->values()->all(),
            ]);
        }
        foreach ($order->paymentVouchers as $voucher) {
            if ((int) $voucher->customer_id !== (int) $order->customer_id || (int) $voucher->order_id !== (int) $order->id) continue;
            $label = match ($voucher->status) {
                'waiting_payment' => 'Phiếu thanh toán đang chờ thanh toán', 'partial_paid' => 'Phiếu thanh toán đã trả một phần',
                'paid' => 'Phiếu thanh toán đã được thanh toán', 'cancelled' => 'Phiếu thanh toán đã hủy',
                default => 'Đã ghi nhận thông tin phiếu thanh toán',
            };
            $add($voucher, 'voucher_recorded', 'payment', 'Đã tạo phiếu thanh toán', 'created_at', ['reference' => $voucher->voucher_code]);
            $add($voucher, 'voucher_snapshot', 'payment', $label, 'updated_at', ['snapshot' => true, 'reference' => $voucher->voucher_code]);
            foreach ($voucher->transactions as $transaction) {
                if ($transaction->status !== 'confirmed') continue;
                $add($transaction, 'payment_received', 'payment', 'Đã ghi nhận khoản thanh toán', 'received_at', ['reference' => $voucher->voucher_code]);
            }
        }
        foreach ($order->invoices as $invoice) {
            if ((int) $invoice->customer_id !== (int) $order->customer_id) continue;
            $add($invoice, 'invoice_recorded', 'payment', 'Đã tạo chứng từ thanh toán', 'created_at', ['reference' => $invoice->invoice_code, 'important' => false]);
            if ($invoice->issued_at) $add($invoice, 'invoice_issued', 'payment', 'Đã phát hành chứng từ thanh toán', 'issued_at', ['reference' => $invoice->invoice_code]);
        }
        foreach ($order->orderTrackings as $tracking) {
            $extra = ['tracking_number' => $tracking->tracking_number, 'reference' => 'Vận đơn #'.$tracking->id,
                'package_ids' => $packages->where('order_tracking_id', $tracking->id)->pluck('id')->map(fn ($id) => (int) $id)->values()->all()];
            $add($tracking, 'tracking_recorded', 'purchase', 'Đã ghi nhận mã vận đơn từ shop', 'created_at', $extra + ['important' => false]);
            if ($tracking->dispatched_at) $add($tracking, 'seller_dispatched', 'purchase', 'Shop đã gửi hàng', 'dispatched_at', $extra);
            $add($tracking, 'tracking_snapshot', 'purchase', match ($tracking->status) {
                'received' => 'Vận đơn có cập nhật tiếp nhận; chưa xác định điểm nhận',
                'pending' => 'Vận đơn đang chờ xử lý', 'dispatched' => 'Vận đơn có trạng thái đã phát hàng',
                default => 'Đã cập nhật thông tin vận đơn',
            }, 'updated_at', $extra + ['snapshot' => true]);
        }
        $parcelRows = [];
        foreach ($packages as $package) {
            $ids = [(int) $package->id];
            $trackingNumber = $package->tracking_number ?: $order->orderTrackings->firstWhere('id', $package->order_tracking_id)?->tracking_number;
            $extra = ['package_ids' => $ids, 'reference' => 'Kiện #'.$package->id, 'tracking_number' => $trackingNumber];
            $add($package, 'package_recorded', 'cn', 'Kho Trung Quốc đã ghi nhận hồ sơ kiện', 'created_at', $extra + ['important' => false]);
            if ($package->status === 'matched') {
                $add($package, 'cn_matched', 'cn', 'Kho Trung Quốc ghi nhận đối khớp kiện', 'updated_at', $extra + ['snapshot' => true, 'important' => true,
                    'reported_received_at' => $package->received_at?->toISOString()]);
            } elseif ($package->received_at) {
                $add($package, 'cn_received', 'cn', 'Kho Trung Quốc đã ghi nhận nhận kiện', 'received_at', $extra);
            }
            foreach ($package->batchPackages as $link) {
                $batch = $link->batch;
                if (! $batch) continue;
                $batchExtra = $extra + ['batch_code' => $batch->batch_code];
                $add($link, 'batch_joined', 'international', 'Kiện được xếp vào lô vận chuyển', 'created_at', $batchExtra + ['important' => false]);
                if ($batch->departed_at) $add($batch, 'batch_departed:'.$package->id, 'international', 'Lô vận chuyển đã xuất kho Trung Quốc', 'departed_at', $batchExtra);
                foreach (CustomerCustomsJourney::events($batch) as $event) {
                    $add($event, $event->event_code.':'.$package->id, 'international', CustomerCustomsJourney::LABELS[$event->event_code],
                        'occurred_at', $batchExtra);
                }
                if ($batch->arrived_at) $add($batch, 'batch_arrived:'.$package->id, 'international', 'Lô vận chuyển đã đến Việt Nam', 'arrived_at', $batchExtra);
            }
            $vnCodes = [];
            foreach ($package->vnPackages as $vn) {
                $vnCodes[] = 'Kiện VN #'.$vn->id;
                $vnExtra = $extra + ['vn_reference' => 'Kiện VN #'.$vn->id];
                if ($vn->scanned_at) $add($vn, 'vn_scanned', 'vn', 'Kho Việt Nam đã quét kiện', 'scanned_at', $vnExtra);
                if ($vn->received_at) $add($vn, 'vn_received', 'vn', 'Kho Việt Nam đã ghi nhận nhận kiện', 'received_at', $vnExtra);
                if ($vn->delivery_status === 'delivered') $add($vn, 'delivery_snapshot', 'delivery', 'Kiện có trạng thái đã giao', 'updated_at', $vnExtra + ['snapshot' => true]);
            }
            $parcelRows[] = ['id' => (int) $package->id, 'label' => 'Kiện #'.$package->id,
                'tracking_number' => $trackingNumber, 'tracking_id' => $package->order_tracking_id,
                'vn_codes' => $vnCodes, 'batch_codes' => $package->batchPackages->pluck('batch.batch_code')->filter()->unique()->values()->all(),
                'recorded_at' => $package->created_at?->toISOString(),
                'source_status_label' => $package->status === 'matched' ? 'Đã đối khớp; chưa khẳng định nhận kho' : 'Đã có hồ sơ kiện tại kho Trung Quốc'];
        }
        foreach ($order->deliveryRequests as $delivery) {
            if ((int) $delivery->customer_id !== (int) $order->customer_id) continue;
            foreach ($delivery->shipments as $shipment) {
                $eventKeys = [];
                foreach ($shipment->trackingEvents->sortBy('id') as $event) {
                    if (in_array($event->source, ['simulated', 'demo'], true) || str_contains((string) $event->source, 'staging')) continue;
                    $title = match ($event->carrier_status ?: $event->internal_status) {
                        'delivered' => 'Đơn vị giao hàng xác nhận đã giao', 'delivering', 'out_for_delivery' => 'Đơn vị giao hàng đang giao cho khách',
                        'returned' => 'Đơn vị giao hàng ghi nhận hoàn hàng', 'cancelled' => 'Đơn vị giao hàng ghi nhận hủy giao',
                        default => 'Đơn vị giao hàng cập nhật hành trình',
                    };
                    $duplicate = $event->event_key ? ($eventKeys[$event->event_key] ?? null) : null;
                    if ($event->event_key && ! $duplicate) $eventKeys[$event->event_key] = $event->getTable().':'.$event->id.':delivery_event';
                    $add($event, 'delivery_event', 'delivery', $title, 'occurred_at', [
                        'reference' => 'Phiếu giao #'.$delivery->id, 'tracking_number' => $shipment->tracking_number,
                        'important' => ! $duplicate && $title !== 'Đơn vị giao hàng cập nhật hành trình',
                        'duplicate_of' => $duplicate,
                    ]);
                }
            }
        }
        // Identity is a source record + occurrence, never title or tracking-number similarity.
        $events = collect($events)->unique('id')->sortBy('occurred_at')->values()->all();
        return ['version' => 1, 'order_id' => (int) $order->id, 'generated_at' => $now->toISOString(),
            'order_status' => $order->status, 'staff_status' => $staffStatus, 'packages' => $parcelRows, 'events' => $events,
            'limitations' => ['Trạng thái hiện tại không thay thế lịch sử chuyển trạng thái.',
                'Mốc giao nội địa gắn với phiếu giao, chưa có liên kết từng kiện thì không gán sang kiện.',
                'Mốc nhân viên tiếp nhận chỉ dựa trên xác nhận tiếp nhận, không suy ra từ lần lưu đơn.',
                'Các sự kiện đối tác và hoàn tiền nội bộ chưa được công khai không nằm trong lịch sử khách hàng.']];
    }
}
