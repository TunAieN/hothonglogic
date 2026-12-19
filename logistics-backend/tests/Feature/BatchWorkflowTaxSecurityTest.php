<?php

namespace Tests\Feature;

use App\Http\Controllers\BatchImportTaxController;
use App\Models\{CnBatch, CnWarehouse, Role, User};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class BatchWorkflowTaxSecurityTest extends TestCase
{
    use DatabaseTransactions;

    private const PERMISSIONS = ['cn_batches.read', 'cn_batches.tax_read', 'cn_batches.journey_read', 'cn_batches.customs_import'];

    public function test_tax_confirmation_requires_staff_authentication_and_write_middleware(): void
    {
        $route = app('router')->getRoutes()->match(Request::create($this->url(1), 'POST'));
        $this->assertSame(BatchImportTaxController::class.'@confirm', $route->getActionName());
        foreach (['auth:api', 'business.writes', 'throttle:60,1', 'support.qa'] as $middleware) {
            $this->assertContains($middleware, $route->gatherMiddleware());
        }
        $this->postJson($this->url(1))->assertUnauthorized();
    }

    public function test_tax_confirmation_requires_each_permission_and_assigned_warehouse(): void
    {
        $this->assertApprovedMysqlTestConnection();
        config(['business.writes_enabled' => true]);
        $batch = $this->batch();

        foreach (self::PERMISSIONS as $missing) {
            $actor = $this->actingStaff(array_values(array_diff(self::PERMISSIONS, [$missing])));
            config(['cn_warehouse.batch_warehouse_assignments' => [$actor->id => [$batch->warehouse_id]]]);
            $this->postJson($this->url($batch->id))->assertForbidden();
        }

        $actor = $this->actingStaff(self::PERMISSIONS);
        config(['cn_warehouse.batch_warehouse_assignments' => [$actor->id => []]]);
        $this->postJson($this->url($batch->id))->assertForbidden();

        config(['cn_warehouse.batch_warehouse_assignments' => [$actor->id => [$batch->warehouse_id]]]);
        $this->postJson($this->url($batch->id))->assertUnprocessable()
            ->assertJsonValidationErrors(['request_key', 'customs_record_id']);
    }

    public function test_tax_confirmation_honors_business_write_lock(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $batch = $this->batch();
        $actor = $this->actingStaff(self::PERMISSIONS);
        config([
            'business.writes_enabled' => false,
            'cn_warehouse.batch_warehouse_assignments' => [$actor->id => [$batch->warehouse_id]],
        ]);
        $this->postJson($this->url($batch->id))->assertStatus(423);
    }

    private function batch(): CnBatch
    {
        $warehouse = CnWarehouse::create(['code' => 'Q'.Str::random(8), 'name' => 'Kho QA xác nhận thuế', 'status' => 'active']);
        return CnBatch::create(['batch_code' => 'QA-TAX-'.Str::uuid(), 'warehouse_id' => $warehouse->id,
            'status' => 'exporting', 'shipping_type' => 'normal', 'departed_at' => now()->subDay(), 'total_weight' => 10]);
    }

    private function actingStaff(array $permission): User
    {
        $role = Role::create(['name' => 'QA Customs '.Str::uuid(), 'permissions' => $permission]);
        $actor = User::query()->create(['name' => 'QA xác nhận thuế', 'email' => Str::uuid().'@qa.test',
            'password' => Str::random(35), 'role_id' => $role->id, 'status' => 'active']);
        Sanctum::actingAs($actor, ['*'], 'api');
        return $actor;
    }

    private function url(int $id): string
    {
        return "/api/cn-batches/{$id}/import-tax/confirm";
    }
}
