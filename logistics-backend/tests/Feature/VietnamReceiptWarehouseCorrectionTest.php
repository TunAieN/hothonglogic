<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Services\Warehouses\Vietnam\VietnamWarehouseReceiptService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class VietnamReceiptWarehouseCorrectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::unprepared(<<<'SQL'
            CREATE TABLE vn_warehouses (id INTEGER PRIMARY KEY, status TEXT, address TEXT);
            CREATE TABLE vn_batch_receipts (id INTEGER PRIMARY KEY, vn_warehouse_id INTEGER, status TEXT,
                confirmed_at TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE vn_packages (id INTEGER PRIMARY KEY, vn_batch_receipt_id INTEGER, received_at TEXT);
            CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT,
                entity_id INTEGER, before_data TEXT, after_data TEXT, ip TEXT, user_agent TEXT, created_at TEXT);
            INSERT INTO vn_warehouses VALUES (1, 'active', 'Test address'), (2, 'inactive', 'Inactive warehouse');
            INSERT INTO vn_batch_receipts VALUES (1057, NULL, 'confirmed', '2026-11-29 11:55:23', NULL, NULL);
            INSERT INTO vn_batch_receipts VALUES (1058, NULL, 'checking', NULL, NULL, NULL);
            INSERT INTO vn_packages VALUES (2512, 1057, '2026-11-29 11:55:23');
            SQL);
    }

    public function test_correction_records_reason_and_preserves_receipt_and_package_confirmation(): void
    {
        $service = app(VietnamWarehouseReceiptService::class);
        $this->assertSame(1, (int) $service->correctConfirmedReceiptWarehouse(1057, 1, 'Verified at pickup', 7)->vn_warehouse_id);
        $this->assertDatabaseHas('vn_batch_receipts', [
            'id' => 1057, 'status' => 'confirmed', 'vn_warehouse_id' => 1, 'confirmed_at' => '2026-11-29 11:55:23',
        ]);
        $this->assertDatabaseHas('vn_packages', ['id' => 2512, 'received_at' => '2026-11-29 11:55:23']);
        $audit = AuditLog::query()->sole();
        $this->assertSame('correct_vietnam_receipt_warehouse', $audit->action);
        $this->assertSame(7, (int) $audit->user_id);
        $this->assertSame(['vn_warehouse_id' => null], $audit->before_data);
        $this->assertSame(['vn_warehouse_id' => 1, 'reason' => 'Verified at pickup'], $audit->after_data);
        $this->assertRejected(409, fn () => $service->correctConfirmedReceiptWarehouse(1057, 1, 'Duplicate', 7));
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_correction_rejects_inactive_warehouses_unconfirmed_receipts_and_blank_reasons(): void
    {
        $service = app(VietnamWarehouseReceiptService::class);
        $this->assertRejected(422, fn () => $service->correctConfirmedReceiptWarehouse(1057, 2, 'Verified', 7));
        $this->assertRejected(409, fn () => $service->correctConfirmedReceiptWarehouse(1058, 1, 'Verified', 7));
        $this->assertRejected(422, fn () => $service->correctConfirmedReceiptWarehouse(1057, 1, '   ', 7));
        $this->assertDatabaseHas('vn_batch_receipts', ['id' => 1057, 'vn_warehouse_id' => null]);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    private function assertRejected(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected receipt warehouse correction to be rejected.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
