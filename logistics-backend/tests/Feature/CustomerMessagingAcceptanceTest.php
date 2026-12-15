<?php

namespace Tests\Feature;

use App\Models as M;
use App\Services\Notifications\CustomerMessaging;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CustomerMessagingFixture;
use Tests\TestCase;

class CustomerMessagingAcceptanceTest extends TestCase
{
    use DatabaseTransactions;

    private M\User $actor;

    private CustomerMessaging $service;

    private string $tag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        $this->tag = 'Q91-'.bin2hex(random_bytes(5));
        $role = M\Role::create(['name' => $this->tag, 'permissions' => ['all']]);
        $this->actor = M\User::create(['name' => $this->tag, 'email' => $this->tag.'@example.test', 'password' => bcrypt('QA-only'), 'status' => 'active', 'role_id' => $role->id]);
        $this->actor->load('role');
        Auth::login($this->actor);
        $this->service = app(CustomerMessaging::class);
        RateLimiter::clear('customer-messaging:'.$this->actor->id);
    }

    private function recipients(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = ['code' => $this->tag.'-'.$i, 'name' => 'QA091 bulk '.$i, 'phone' => '+84900000000', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('customers')->insert($rows);

        return DB::table('customers')->where('code', 'like', $this->tag.'-%')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function draft(array $ids, array $extra = []): array
    {
        return array_replace(['customer_ids' => $ids, 'type' => 'general', 'title' => 'QA091 nghiệm thu', 'body' => 'Chỉ gửi fixture QA cô lập.', 'priority' => 'normal'], $extra);
    }

    private function countKey(string $key): int
    {
        return M\CustomerNotification::where('idempotency_key', 'like', 'manual:'.$this->actor->id.':'.$key.':%')->count();
    }

    public static function scales(): array
    {
        return [[1], [10], [50], [51], [500]];
    }

    #[DataProvider('scales')]
    public function test_exact_recipient_count_and_safe_retry_at_each_scale(int $count): void
    {
        $ids = $this->recipients($count);
        $preview = $this->service->preview($this->actor, $this->draft($ids));
        $key = (string) Str::uuid();
        $this->assertCount($count, $preview['recipients']);
        $first = [];
        $again = [];
        for ($offset = 0; $offset < $count; $offset += 50) {
            $first = [...$first, ...$this->service->send($this->actor, $preview['token'], $key, $offset)];
        }
        $this->assertCount($count, $first);
        $this->assertSame($count, $this->countKey($key));
        $this->assertSame(array_fill(0, $count, 'sent'), array_column($first, 'status'));
        for ($offset = 0; $offset < $count; $offset += 50) {
            $again = [...$again, ...$this->service->send($this->actor, $preview['token'], $key, $offset)];
        }
        $this->assertSame(array_column($first, 'id'), array_column($again, 'id'));
        $this->assertSame($count, $this->countKey($key));
    }

    public function test_501_recipients_are_rejected_not_truncated_in_preview_and_audience(): void
    {
        $ids = $this->recipients(501);
        try {
            $this->service->preview($this->actor, $this->draft($ids));
            $this->fail('501 accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('customer_ids', $e->errors());
        }
        $this->expectException(HttpException::class);
        $this->service->audience($this->actor, ['all' => true]);
    }

    public function test_lost_response_reload_and_retry_returns_existing_notification(): void
    {
        $input = $this->draft($this->recipients(10));
        $preview = $this->service->preview($this->actor, $input);
        $key = (string) Str::uuid();
        $this->service->send($this->actor, $preview['token'], $key); // response deliberately discarded
        $restored = json_decode(json_encode(['token' => $preview['token'], 'key' => $key]), true);
        $newRequest = app(CustomerMessaging::class)->send($this->actor, $restored['token'], $restored['key']);
        $this->assertCount(10, $newRequest);
        $this->assertSame(10, $this->countKey($key));
    }

    public function test_expired_token_between_batches_requires_preview_but_preserves_same_key(): void
    {
        $input = $this->draft($this->recipients(51));
        $preview = $this->service->preview($this->actor, $input);
        $key = (string) Str::uuid();
        $this->service->send($this->actor, $preview['token'], $key);
        $this->travel(16)->minutes();
        try {
            $this->service->send($this->actor, $preview['token'], $key, 50);
            $this->fail('Expired preview accepted');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $fresh = $this->service->preview($this->actor, $input);
        $this->service->send($this->actor, $fresh['token'], $key, 0);
        $this->service->send($this->actor, $fresh['token'], $key, 50);
        $this->assertSame(51, $this->countKey($key));
    }

    public function test_revoked_bulk_permission_between_batches_stops_remaining_recipient(): void
    {
        $preview = $this->service->preview($this->actor, $this->draft($this->recipients(51)));
        $key = (string) Str::uuid();
        $this->service->send($this->actor, $preview['token'], $key);
        $this->actor->role->permissions = ['customer_notifications.send', 'customer_notifications.send_general', 'customer_notifications.customers_all', 'customers.read'];
        try {
            $this->service->send($this->actor, $preview['token'], $key, 50);
            $this->fail('Revoked bulk permission accepted');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(50, $this->countKey($key));
    }

    public function test_rate_limit_rejects_21st_send_request_without_duplicate(): void
    {
        $preview = $this->service->preview($this->actor, $this->draft($this->recipients(1)));
        $key = (string) Str::uuid();
        for ($i = 0; $i < 20; $i++) {
            $this->service->send($this->actor, $preview['token'], $key);
        }
        try {
            $this->service->send($this->actor, $preview['token'], $key);
            $this->fail('Rate limit not applied');
        } catch (HttpException $e) {
            $this->assertSame(429, $e->getStatusCode());
        }
        $this->assertSame(1, $this->countKey($key));
    }

    public static function changedContexts(): array
    {
        return [['orders'], ['vouchers'], ['cn_packages'], ['vn_packages'], ['support'], ['slips'], ['tasks']];
    }

    #[DataProvider('changedContexts')]
    public function test_changed_customer_relation_after_preview_is_rejected_before_save(string $kind): void
    {
        $g = CustomerMessagingFixture::graph($this->actor, $this->tag);
        $key = (string) Str::uuid();
        $id = match ($kind) {
            'orders' => $g['orders'][0]->id, 'vouchers' => $g['voucher']->id,
            'cn_packages' => $g['package']->id, 'vn_packages' => $g['vp']->id,
            'support' => $g['case']->id, 'slips' => $g['slip']->id, 'tasks' => $g['task']->id,
        };
        $preview = $this->service->preview($this->actor, $this->draft([$g['customers'][0]->id], ['type' => 'order', 'context_kind' => $kind, 'context_id' => $id]));
        match ($kind) {
            'orders' => $g['orders'][0]->update(['customer_id' => $g['customers'][1]->id]),
            'vouchers' => $g['voucher']->update(['customer_id' => $g['customers'][1]->id]),
            'cn_packages', 'vn_packages' => $g['package']->update(['order_id' => $g['orders'][1]->id, 'order_tracking_id' => null]),
            'support' => $g['case']->update(['customer_id' => $g['customers'][1]->id]),
            'slips' => $g['slip']->update(['customer_id' => $g['customers'][1]->id]),
            'tasks' => $g['task']->orders()->detach($g['orders'][0]->id),
        };
        try {
            $this->service->send($this->actor, $preview['token'], $key);
            $this->fail('Changed relation accepted');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame(0, $this->countKey($key));
    }

    public function test_all_business_contexts_use_persisted_customer_and_safe_links(): void
    {
        $g = CustomerMessagingFixture::graph($this->actor, $this->tag);
        $customer = $g['customers'][0]->id;
        $contexts = ['customers' => $customer, 'orders' => $g['orders'][0]->id, 'purchases' => $g['purchase']->id, 'cn_tracking' => $g['tracking']->id, 'cn_packages' => $g['package']->id, 'vn_packages' => $g['vp']->id, 'vouchers' => $g['voucher']->id, 'slips' => $g['slip']->id, 'support' => $g['case']->id];
        foreach ($contexts as $kind => $id) {
            $context = $this->service->context($this->actor, $kind, $id);
            $this->assertSame([$customer], array_column($context['customers'], 'id'), $kind);
            $preview = $this->service->preview($this->actor, $this->draft([$customer], ['context_kind' => $kind, 'context_id' => $id]));
            $expected = match ($kind) {
                'orders', 'purchases', 'cn_tracking', 'cn_packages', 'vn_packages' => '/tai-khoan/don-mua-ho/chi-tiet?id='.$g['orders'][0]->id,
                'vouchers' => '/tai-khoan/thanh-toan-don?voucher='.$g['voucher']->id,
                'support' => '/tai-khoan/ho-tro?case='.$g['case']->id,
                default => null,
            };
            $this->assertSame($expected, $preview['action_url'], $kind.' customer link');
        }
        $context = $this->service->context($this->actor, 'tasks', $g['task']->id);
        $this->assertCount(2, $context['customers']);
        foreach ($g['customers'] as $recipient) {
            $preview = $this->service->preview($this->actor, $this->draft([$recipient->id], ['context_kind' => 'tasks', 'context_id' => $g['task']->id]));
            $this->assertSame($recipient->id, $preview['recipients'][0]['id']);
            $this->assertNull($preview['action_url']);
        }
    }

    public function test_current_roles_require_send_and_can_use_assigned_non_owner_context(): void
    {
        $snapshot = json_decode(file_get_contents(base_path('../artifacts/customer-messaging-acceptance-20261213/main-readonly.json')), true);
        $g = CustomerMessagingFixture::graph($this->actor, $this->tag);
        $matrix = [];
        $map = ['admin' => ['orders', $g['orders'][0]->id, 'order'], 'sales_staff' => ['orders', $g['orders'][0]->id, 'purchase'], 'customer_service' => ['support', $g['case']->id, 'support'], 'china_warehouse_staff' => ['cn_packages', $g['package']->id, 'cn_warehouse'], 'vietnam_warehouse_staff' => ['vn_packages', $g['vp']->id, 'vn_warehouse'], 'accountant' => ['vouchers', $g['voucher']->id, 'payment'], 'shipping_staff' => ['tasks', $g['task']->id, 'delivery']];
        foreach ($snapshot['roles'] as $role) {
            if (! isset($map[$role['key']])) {
                continue;
            }
            [$kind,$id,$type] = $map[$role['key']];
            $permissions = json_decode($role['permissions'], true);
            $this->actor->role->key = $role['key'];
            $this->actor->department = match ($role['key']) {
                'sales_staff' => 'sales', 'customer_service' => 'customer_service', 'china_warehouse_staff' => 'china_warehouse',
                'vietnam_warehouse_staff' => 'vietnam_warehouse', 'accountant' => 'accounting', 'shipping_staff' => 'operations', default => null,
            };
            $this->actor->role->permissions = $permissions;
            $canSend = in_array('all', $permissions, true) || in_array('customer_notifications.send', $permissions, true);
            $matrix[$role['key']] = ['as_is_send' => $canSend, 'scope_probe' => null];
            if ($role['key'] === 'admin') {
                $this->assertNotEmpty($this->service->context($this->actor, $kind, $id)['customers']);
                $matrix[$role['key']]['scope_probe'] = 'allowed_existing_all';

                continue;
            }
            $this->assertFalse($canSend);
            try {
                $this->service->catalog($this->actor);
                $this->fail('Current Main role unexpectedly has send access');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
            $this->actor->role->permissions = [...$permissions, 'customer_notifications.send', 'customer_notifications.send_'.$type];
            config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$g['cn']->id]]]);
            $this->assertNotEmpty($this->service->context($this->actor, $kind, $id)['customers']);
            $this->assertSame(0, $this->service->customers($this->actor)->whereIn('id', array_column($this->service->context($this->actor, $kind, $id)['customers'], 'id'))->count());
            $matrix[$role['key']]['scope_probe'] = 'PASS_context_only_customer_pool_unchanged';
        }
        file_put_contents(base_path('../artifacts/customer-messaging-scope-20261213/role-matrix.json'), json_encode($matrix, JSON_PRETTY_PRINT));
    }
}
