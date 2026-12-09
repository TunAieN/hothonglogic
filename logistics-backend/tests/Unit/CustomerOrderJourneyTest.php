<?php

namespace Tests\Unit;

use App\Models\{Order, CnPackage, CnBatchPackage, CnBatch, VnPackage, OrderTracking, TaobaoPurchaseOrder, TaobaoPurchaseOrderItem, PaymentVoucher, PaymentTransaction, Invoice, DeliveryRequest, Shipment, ShipmentTrackingEvent, AuditLog};
use App\Services\Customer\CustomerOrderJourney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

/** Pure in-memory projection tests: no database connection or business writes. */
class CustomerOrderJourneyTest extends TestCase
{
    private function model(string $class, int $id, array $attributes = [], array $relations = []): Model
    {
        $model = new $class;
        $model->setDateFormat('Y-m-d H:i:s');
        $model->forceFill(['id' => $id, 'created_at' => '2026-12-01 13:39:00', 'updated_at' => '2026-12-05 08:00:00', ...$attributes]);
        foreach ($relations as $name => $value) $model->setRelation($name, $value);
        return $model;
    }

    private function order(array $relations = []): Order
    {
        return $this->model(Order::class, 91, ['customer_id' => 8, 'order_code' => 'REQ-QA-91', 'status' => 'receiving'], [
            'orderTrackings' => collect(), 'taobaoPurchaseOrders' => collect(), 'paymentVouchers' => collect(), 'invoices' => collect(), 'deliveryRequests' => collect(), ...$relations,
        ]);
    }

    private function project(Order $order, ?Collection $packages = null, ?Collection $audits = null): array
    {
        return (new CustomerOrderJourney)->build($order, $packages ?? collect(), $audits ?? collect(), CarbonImmutable::parse('2026-12-06T00:00:00Z'));
    }

    public function test_new_order_only_has_created_and_explicit_snapshot_without_fabricated_acceptance(): void
    {
        $result = $this->project($this->order());
        $this->assertSame(['created', 'order_snapshot'], array_column($result['events'], 'type'));
        $this->assertEmpty($result['packages']);
        $this->assertFalse($result['events'][1]['verified']);
    }

    public function test_invoice_issued_and_voucher_waiting_do_not_emit_successful_payment(): void
    {
        $voucher = $this->model(PaymentVoucher::class, 1, ['order_id' => 91, 'customer_id' => 8, 'voucher_code' => 'PV-QA', 'status' => 'waiting_payment'], ['transactions' => collect()]);
        $invoice = $this->model(Invoice::class, 2, ['customer_id' => 8, 'invoice_code' => 'CT-QA', 'status' => 'issued', 'issued_at' => '2026-12-02 00:00:00']);
        $result = $this->project($this->order(['paymentVouchers' => collect([$voucher]), 'invoices' => collect([$invoice])]));
        $this->assertContains('invoice_issued', array_column($result['events'], 'type'));
        $this->assertNotContains('payment_received', array_column($result['events'], 'type'));
        $this->assertStringNotContainsString('Đã ghi nhận khoản thanh toán', json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    public function test_only_confirmed_transactions_of_owned_order_vouchers_are_public(): void
    {
        $tx = fn ($id, $status) => $this->model(PaymentTransaction::class, $id, ['status' => $status, 'received_at' => '2026-12-02 00:00:00', 'note' => 'PRIVATE', 'bank_transaction_code' => 'SECRET']);
        $voucher = $this->model(PaymentVoucher::class, 1, ['order_id' => 91, 'customer_id' => 8, 'status' => 'partial_paid'], ['transactions' => collect([$tx(1, 'confirmed'), $tx(2, 'cancelled')])]);
        $foreign = $this->model(PaymentVoucher::class, 3, ['order_id' => 91, 'customer_id' => 999, 'status' => 'paid'], ['transactions' => collect([$tx(3, 'confirmed')])]);
        $result = $this->project($this->order(['paymentVouchers' => collect([$voucher, $foreign])]));
        $this->assertCount(1, array_filter($result['events'], fn ($e) => $e['type'] === 'payment_received'));
        $this->assertStringNotContainsString('SECRET', json_encode($result));
        $this->assertStringNotContainsString('PRIVATE', json_encode($result));
    }

    public function test_matched_does_not_emit_a_received_milestone_even_with_received_at(): void
    {
        $package = $this->model(CnPackage::class, 501, ['status' => 'matched', 'received_at' => '2026-12-01 13:52:00', 'tracking_number' => 'A'], ['batchPackages' => collect(), 'vnPackages' => collect()]);
        $result = $this->project($this->order(), collect([$package]));
        $this->assertNotContains('cn_received', array_column($result['events'], 'type'));
        $match = collect($result['events'])->firstWhere('type', 'cn_matched');
        $this->assertTrue($match['snapshot']);
        $this->assertFalse($match['verified']);
        $this->assertSame('updated_at', $match['time_field']);
    }

    public function test_package_relationships_preserve_multiple_batches_and_partial_vn_arrivals(): void
    {
        $packages = collect();
        foreach ([501, 502] as $id) {
            $batch = $this->model(CnBatch::class, $id, ['batch_code' => 'LO-'.$id, 'departed_at' => '2026-12-03 00:00:00']);
            $link = $this->model(CnBatchPackage::class, $id, [], ['batch' => $batch]);
            $vn = $this->model(VnPackage::class, 801, ['received_at' => '2026-12-05 08:00:00', 'delivery_status' => 'pending']);
            $packages->push($this->model(CnPackage::class, $id, ['status' => 'matched'], ['batchPackages' => collect([$link]), 'vnPackages' => $id === 501 ? collect([$vn]) : collect()]));
        }
        $result = $this->project($this->order(), $packages);
        $this->assertCount(2, $result['packages']);
        $vn = collect($result['events'])->firstWhere('type', 'vn_received');
        $this->assertSame([501], $vn['package_ids']);
        $this->assertSame([], $result['packages'][1]['vn_codes']);
    }

    public function test_tracking_received_is_neutral_and_times_remain_unmodified_with_flags(): void
    {
        $trackings = collect([
            $this->model(OrderTracking::class, 81, ['status' => 'received', 'dispatched_at' => '2026-12-01 00:00:00']),
            $this->model(OrderTracking::class, 82, ['status' => 'received', 'dispatched_at' => '2026-12-14 00:00:00']),
        ]);
        $result = $this->project($this->order(['orderTrackings' => $trackings]));
        $dispatched = collect($result['events'])->where('type', 'seller_dispatched')->values();
        $this->assertContains('before_order', $dispatched[0]['flags']);
        $this->assertContains('future_time', $dispatched[1]['flags']);
        $this->assertFalse($dispatched[0]['verified']);
        $this->assertSame('2026-12-14T00:00:00.000000Z', $dispatched[1]['occurred_at']);
        $this->assertStringContainsString('chưa xác định điểm nhận', collect($result['events'])->firstWhere('type', 'tracking_snapshot')['title']);
    }

    public function test_multiple_shop_purchases_are_scoped_and_preserve_missing_purchase_times(): void
    {
        $items = collect([$this->model(TaobaoPurchaseOrderItem::class, 1, ['quantity' => 2])]);
        $purchases = collect();
        foreach (['confirmed', 'confirmed', 'recorded', 'draft'] as $i => $status) $purchases->push($this->model(TaobaoPurchaseOrder::class, $i+1, ['order_id' => 91, 'status' => $status, 'note' => 'INTERNAL'], ['items' => $items]));
        $result = $this->project($this->order(['taobaoPurchaseOrders' => $purchases]));
        $rows = collect($result['events'])->where('type', 'purchase_confirmed');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) $this->assertContains('missing_time', $row['flags']);
        $this->assertStringNotContainsString('INTERNAL', json_encode($result));
    }

    public function test_delivery_replays_keep_record_ids_and_do_not_leak_payloads_or_invent_package_links(): void
    {
        $trackingEvents = collect();
        foreach (['webhook', 'webhook', 'simulated', 'ghn_staging_webhook'] as $i => $source) $trackingEvents->push($this->model(ShipmentTrackingEvent::class, $i+1, ['source' => $source, 'event_key' => 'same-key', 'carrier_status' => 'delivered', 'occurred_at' => '2026-12-05 10:00:00', 'raw_payload' => ['private' => 'SECRET'], 'description' => 'PRIVATE']));
        $shipment = $this->model(Shipment::class, 1, ['tracking_number' => 'GHN-QA'], ['trackingEvents' => $trackingEvents]);
        $delivery = $this->model(DeliveryRequest::class, 1, ['customer_id' => 8], ['shipments' => collect([$shipment])]);
        $result = $this->project($this->order(['deliveryRequests' => collect([$delivery])]));
        $rows = collect($result['events'])->where('type', 'delivery_event')->values();
        $this->assertCount(2, $rows);
        $this->assertSame($rows[0]['id'], $rows[1]['duplicate_of']);
        $this->assertSame([], $rows[0]['package_ids']);
        $json = json_encode($result);
        foreach (['SECRET', 'PRIVATE', 'same-key', 'raw_payload'] as $private) $this->assertStringNotContainsString($private, $json);
    }

    public function test_only_allowlisted_audit_actions_are_shown_without_diff_or_staff_notes(): void
    {
        $audits = collect([$this->model(AuditLog::class, 1, ['action' => 'purchase_checkout_updated', 'new_values' => ['secret' => 'PRIVATE']]), $this->model(AuditLog::class, 2, ['action' => 'internal_investigation'])]);
        $result = $this->project($this->order(), null, $audits);
        $this->assertContains('purchase_checkout_updated', array_column($result['events'], 'type'));
        $this->assertNotContains('internal_investigation', array_column($result['events'], 'type'));
        $this->assertStringNotContainsString('PRIVATE', json_encode($result));
    }

    public function test_staff_acceptance_requires_its_own_source_and_does_not_publish_staff_identity(): void
    {
        $assignment = $this->model(\App\Models\OrderPurchaseAssignment::class, 91, ['order_id' => 91, 'owner_id' => 999, 'accepted_at' => null]);
        $order = $this->order(['journeyAssignment' => $assignment]);
        $waiting = $this->project($order);
        $this->assertStringContainsString('đang chờ nhân viên', $waiting['staff_status']);
        $this->assertNotContains('order_received', array_column($waiting['events'], 'type'));
        $assignment->accepted_at = '2026-12-02 00:00:00';
        $accepted = $this->project($order);
        $this->assertTrue(collect($accepted['events'])->firstWhere('type', 'order_received')['verified']);
        $this->assertStringNotContainsString('owner_id', json_encode($accepted));
        $assignment->accepted_at = '2026-12-14 00:00:00';
        $future = $this->project($order);
        $this->assertFalse(collect($future['events'])->firstWhere('type', 'order_received')['verified']);
        $this->assertStringContainsString('đối chiếu', $future['staff_status']);
    }

    public function test_only_public_refund_execution_is_a_payment_milestone(): void
    {
        $public = $this->model(\App\Models\CaseAction::class, 1, ['support_case_id' => 12, 'internal' => false, 'action' => 'refund_execute', 'data' => ['reference' => 'PRIVATE']]);
        $private = $this->model(\App\Models\CaseAction::class, 2, ['support_case_id' => 12, 'internal' => true, 'action' => 'refund_execute']);
        $result = $this->project($this->order(['journeyRefundActions' => collect([$public, $private])]));
        $this->assertCount(1, collect($result['events'])->where('type', 'refund_executed'));
        $this->assertStringNotContainsString('PRIVATE', json_encode($result));
    }

    public function test_purchase_and_tracking_events_join_parcels_by_foreign_keys_never_matching_text(): void
    {
        $a = $this->model(OrderTracking::class, 81, ['order_id' => 91, 'tracking_number' => 'SAME', 'status' => 'received']);
        $b = $this->model(OrderTracking::class, 82, ['order_id' => 91, 'tracking_number' => 'SAME', 'status' => 'received']);
        $purchase = $this->model(TaobaoPurchaseOrder::class, 11, ['order_id' => 91, 'status' => 'confirmed'], ['items' => collect(), 'trackings' => collect([$a])]);
        $packages = collect();
        foreach ([501 => 81, 502 => 82] as $id => $trackingId) $packages->push($this->model(CnPackage::class, $id, ['status' => 'matched', 'order_tracking_id' => $trackingId, 'tracking_number' => 'SAME'], ['batchPackages' => collect(), 'vnPackages' => collect()]));
        $result = $this->project($this->order(['orderTrackings' => collect([$a, $b]), 'taobaoPurchaseOrders' => collect([$purchase])]), $packages);
        $this->assertSame([501], collect($result['events'])->firstWhere('type', 'purchase_confirmed')['package_ids']);
        $this->assertSame([501], collect($result['events'])->firstWhere('id', 'order_trackings:81:tracking_snapshot')['package_ids']);
        $this->assertSame([502], collect($result['events'])->firstWhere('id', 'order_trackings:82:tracking_snapshot')['package_ids']);
    }

    public function test_customer_cancellation_is_a_real_audit_milestone_without_duplicate_main_snapshot(): void
    {
        $order = $this->order();
        $order->status = 'cancelled';
        $audit = $this->model(AuditLog::class, 8, ['action' => 'customer_self_cancel', 'after_data' => ['reason' => 'Khách chọn lại sản phẩm', 'internal_note' => 'PRIVATE']]);
        $result = $this->project($order, null, collect([$audit]));
        $this->assertTrue(collect($result['events'])->firstWhere('type', 'customer_self_cancel')['important']);
        $this->assertFalse(collect($result['events'])->firstWhere('type', 'order_snapshot')['important']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($result));
        $this->assertSame('Khách chọn lại sản phẩm', collect($result['events'])->firstWhere('type', 'customer_self_cancel')['reason']);
    }
}
