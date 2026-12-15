<?php

namespace Tests\Feature;

use App\Exceptions\CnPackageInputException;
use App\GraphQL\Resolvers\CnBatchResolver;
use App\Models\{CnPackage, Role, User};
use App\Services\Warehouses\China\DispatchProgress;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CnPackingValidationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
    }

    private function fields(array $override = []): array
    {
        return DispatchProgress::normalize(array_replace([
            'packaging_type' => 'carton', 'transport_container_count' => 1,
            'actual_batch_weight' => 1.1, 'package_material_weight' => 0.1,
            'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10,
        ], $override));
    }

    private function rejected(callable $action, string $message = ''): void
    {
        try {
            $action();
            $this->fail('Invalid packing was accepted');
        } catch (CnPackageInputException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        }
    }

    public function test_geometry_weight_and_numeric_boundaries(): void
    {
        $cube = new CnPackage(['weight' => 1, 'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10]);
        foreach ([10, 12] as $side) {
            DispatchProgress::checkPacking($this->fields(['actual_length' => $side, 'actual_width' => $side, 'actual_height' => $side]), 1, true, [$cube]);
        }
        $this->rejected(fn () => DispatchProgress::checkPacking($this->fields(['actual_height' => 1]), 1, false, [$cube]), 'chứa vừa');
        $rectangle = new CnPackage(['weight' => 1, 'actual_length' => 10, 'actual_width' => 20, 'actual_height' => 30]);
        DispatchProgress::checkPacking($this->fields(['actual_length' => 30, 'actual_width' => 10, 'actual_height' => 20]), 1, true, [$rectangle]);
        $this->rejected(fn () => DispatchProgress::checkPacking($this->fields(['actual_length' => 60]), 1, true, [$rectangle]), 'xoay');
        $this->rejected(fn () => DispatchProgress::checkPacking($this->fields(['actual_batch_weight' => 2.1]), 2, true, [$cube, $cube]), 'Thể tích');
        // Existing dimensions are total batch volume once. Two containers do not double it.
        $multi = ['transport_container_count' => 2, 'actual_batch_weight' => 2.1];
        $this->rejected(fn () => DispatchProgress::checkPacking($this->fields($multi), 2, true, [$cube, $cube]), 'Thể tích');
        DispatchProgress::checkPacking($this->fields($multi + ['actual_height' => 20]), 2, true, [$cube, $cube]);
        foreach ([0.9, 1] as $gross) {
            $this->rejected(fn () => DispatchProgress::checkPacking($this->fields(['actual_batch_weight' => $gross]), 1, false, [$cube]), 'Khối lượng');
        }
        foreach ([0, -1, INF, NAN, 'invalid'] as $value) {
            $this->rejected(fn () => $this->fields(['actual_height' => $value]));
        }
        foreach ([0, -1, 1.5, INF] as $value) {
            $this->rejected(fn () => $this->fields(['transport_container_count' => $value]));
        }
        $this->rejected(fn () => $this->fields(['package_material_weight' => -0.1]));
        $cube->actual_length = null;
        $this->rejected(fn () => DispatchProgress::checkPacking($this->fields(), 1, true, [$cube]), 'thiếu kích thước');
    }

    public function test_direct_api_draft_reopen_and_stale_database_measurements(): void
    {
        $key = 'PACK-'.Str::random(10);
        $role = Role::create(['name' => $key, 'permissions' => ['all']]);
        $user = User::factory()->create(['role_id' => $role->id, 'status' => 'active']);
        $this->actingAs($user, 'api');
        $cn = DB::table('cn_warehouses')->insertGetId(['code' => $key, 'name' => $key, 'status' => 'active']);
        $vn = DB::table('vn_warehouses')->insertGetId(['code' => $key, 'name' => $key, 'address' => 'QA', 'status' => 'active']);
        $customer = DB::table('customers')->insertGetId(['code' => $key, 'name' => $key, 'phone' => '0900000012']);
        $order = DB::table('orders')->insertGetId(['order_code' => $key, 'customer_id' => $customer]);
        $item = DB::table('order_items')->insertGetId(['order_id' => $order, 'product_name' => 'QA packing', 'quantity' => 1]);
        $batch = DB::table('cn_batches')->insertGetId(['warehouse_id' => $cn, 'batch_code' => $key, 'status' => 'pending']);
        $package = DB::table('cn_packages')->insertGetId(['warehouse_id' => $cn, 'order_id' => $order,
            'tracking_number' => $key, 'weight' => 1, 'actual_length' => 10, 'actual_width' => 10, 'actual_height' => 10,
            'status' => 'matched', 'received_at' => now()]);
        DB::table('cn_package_items')->insert(['cn_package_id' => $package, 'order_item_id' => $item, 'quantity' => 1]);
        DB::table('cn_batch_packages')->insert(['cn_batch_id' => $batch, 'cn_package_id' => $package]);
        $resolver = app(CnBatchResolver::class);
        $this->postJson('/graphql', ['query' => 'query($id: ID!) { cnBatch(id:$id) { packages { actual_length actual_width actual_height } } }',
            'variables' => ['id' => (string) $batch]])->assertOk()->assertJsonMissingPath('errors')
            ->assertJsonPath('data.cnBatch.packages.0.actual_length', 10)
            ->assertJsonPath('data.cnBatch.packages.0.actual_width', 10)
            ->assertJsonPath('data.cnBatch.packages.0.actual_height', 10);
        $version = $resolver->dispatchReview(null, ['id' => $batch])['version'];
        $input = ['expected_revision' => 0, 'review_version' => $version, 'step' => 1, 'complete' => true,
            'reviewed_package_ids' => [$package], 'review_checks' => ['reviewedList', 'reviewedIssues', 'reviewedRoute'],
            'fields' => $this->fields(['destination_warehouse_id' => $vn, 'shipping_type' => 'normal'])];
        $query = 'mutation($id: ID!, $input: SaveCnBatchDispatchProgressInput!) { saveCnBatchDispatchProgress(id:$id,input:$input) { revision completed_through fields { actual_height actual_batch_weight } } }';
        $api = fn ($data) => $this->postJson('/graphql', ['query' => $query, 'variables' => ['id' => (string) $batch, 'input' => $data]]);
        $invalid = $input;
        $invalid['fields']['actual_height'] = 1;
        $response = $api($invalid)->assertOk();
        $this->assertStringContainsString('chứa vừa', $response->json('errors.0.message'));
        $this->assertNull(DB::table('cn_batches')->where('id', $batch)->value('dispatch_progress'));
        $api($input)->assertOk()->assertJsonPath('data.saveCnBatchDispatchProgress.revision', 1);
        $input['expected_revision'] = 1;
        $input['step'] = 2;
        $api($input)->assertOk()->assertJsonPath('data.saveCnBatchDispatchProgress.completed_through', 2);
        $reopened = $resolver->dispatchReview(null, ['id' => $batch])['progress'];
        $this->assertEquals(10, $reopened['fields']['actual_height']);
        $this->assertFalse($reopened['needs_review']);
        $input['step'] = 3;
        $input['expected_revision'] = 2;
        $input['fields']['carrier_name'] = 'QA carrier';
        $input['fields']['departed_at'] = now()->utc()->subMinute()->toDateTimeString();
        $input['fields']['expected_arrival_at'] = now()->utc()->addDays(3)->toDateTimeString();
        $api($input)->assertOk()->assertJsonPath('data.saveCnBatchDispatchProgress.completed_through', 3);
        $ready = DB::table('cn_batches')->where('id', $batch)->value('dispatch_progress');
        $legacyInvalid = json_decode($ready, true);
        $legacyInvalid['fields']['actual_height'] = 1;
        DB::table('cn_batches')->where('id', $batch)->update(['dispatch_progress' => json_encode($legacyInvalid)]);
        $this->rejected(fn () => $resolver->dispatch(null, ['id' => $batch, 'input' => ['progress_revision' => 3]]), 'chứa vừa');
        $this->assertSame('pending', DB::table('cn_batches')->where('id', $batch)->value('status'));
        DB::table('cn_batches')->where('id', $batch)->update(['dispatch_progress' => $ready]);
        DB::table('cn_packages')->where('id', $package)->update(['actual_height' => 20]);
        $stale = $resolver->dispatchReview(null, ['id' => $batch]);
        $this->assertTrue($stale['progress']['needs_review']);
        $this->assertSame(0, $stale['progress']['completed_through']);
        $input['expected_revision'] = 3;
        $this->rejected(fn () => $resolver->dispatch(null, ['id' => $batch, 'input' => ['progress_revision' => 3]]), 'Dữ liệu lô đã thay đổi');
        $this->assertStringContainsString('Dữ liệu lô đã thay đổi', $api($input)->json('errors.0.message'));
        $input['review_version'] = $stale['version'];
        $input['step'] = 1;
        $this->assertStringContainsString('chứa vừa', $api($input)->json('errors.0.message'));
        DB::table('cn_packages')->where('id', $package)->update(['actual_height' => 10]);
        DB::table('cn_batch_packages')->where('cn_batch_id', $batch)->delete();
        $this->assertTrue($resolver->dispatchReview(null, ['id' => $batch])['progress']['needs_review']);
        $this->assertSame('pending', DB::table('cn_batches')->where('id', $batch)->value('status'));
        DB::table('cn_batch_packages')->insert(['cn_batch_id' => $batch, 'cn_package_id' => $package]);
        $dispatched = $resolver->dispatch(null, ['id' => $batch, 'input' => ['progress_revision' => 3]]);
        $this->assertSame('exporting', $dispatched->status);
        $this->assertEquals(1.1, $dispatched->actual_batch_weight);
        $this->assertEquals(0.1, $dispatched->package_material_weight);
        $this->assertEquals(0.001, $dispatched->actual_volume);
    }
}
