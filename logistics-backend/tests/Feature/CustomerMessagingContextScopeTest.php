<?php

namespace Tests\Feature;

use App\Models as M;
use App\Services\Lookups\LookupCatalog;
use App\Services\Notifications\CustomerMessaging;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CustomerMessagingFixture;
use Tests\TestCase;

class CustomerMessagingContextScopeTest extends TestCase
{
    use DatabaseTransactions;

    private M\User $actor;

    private array $graph;

    private CustomerMessaging $service;

    private string $kind;

    private string $type;

    private int $contextId;

    private string $tag;

    public static function roles(): array
    {
        return array_map(fn ($role) => [$role], ['sales_staff', 'customer_service', 'china_warehouse_staff', 'vietnam_warehouse_staff', 'accountant', 'shipping_staff']);
    }

    private function fixture(string $roleKey): void
    {
        $this->assertApprovedMysqlTestConnection();
        $snapshot = json_decode(file_get_contents(base_path('../artifacts/customer-messaging-acceptance-20261213/main-readonly.json')), true);
        $role = collect($snapshot['roles'])->firstWhere('key', $roleKey);
        [$this->kind, $this->type, $department] = match ($roleKey) {
            'sales_staff' => ['orders', 'purchase', 'sales'], 'customer_service' => ['support', 'support', 'customer_service'],
            'china_warehouse_staff' => ['cn_packages', 'cn_warehouse', 'china_warehouse'], 'vietnam_warehouse_staff' => ['vn_packages', 'vn_warehouse', 'vietnam_warehouse'],
            'accountant' => ['vouchers', 'payment', 'accounting'], 'shipping_staff' => ['tasks', 'delivery', 'operations'],
        };
        $this->tag = 'QCTX-'.bin2hex(random_bytes(5));
        $permissions = [...json_decode($role['permissions'], true), 'customer_notifications.read', 'customer_notifications.send', 'customer_notifications.send_'.$this->type];
        $clone = M\Role::create(['name' => $this->tag, 'permissions' => $permissions]);
        $this->actor = M\User::create(['name' => $this->tag, 'email' => $this->tag.'@example.test', 'password' => bcrypt('QA-only'), 'status' => 'active', 'department' => $department, 'role_id' => $clone->id]);
        $this->actor->load('role');
        $this->graph = CustomerMessagingFixture::graph($this->actor, $this->tag);
        $this->contextId = match ($this->kind) {
            'orders' => $this->graph['orders'][0]->id, 'support' => $this->graph['case']->id,
            'cn_packages' => $this->graph['package']->id, 'vn_packages' => $this->graph['vp']->id,
            'vouchers' => $this->graph['voucher']->id, 'tasks' => $this->graph['task']->id,
        };
        config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => [$this->graph['cn']->id]]]);
        Auth::login($this->actor);
        $this->service = app(CustomerMessaging::class);
    }

    private function draft(): array
    {
        return ['customer_ids' => [$this->graph['customers'][0]->id], 'context_kind' => $this->kind, 'context_id' => $this->contextId,
            'type' => $this->type, 'title' => $this->tag, 'body' => 'QA scope fixture only', 'priority' => 'normal'];
    }

    private function denied(callable $call, array $codes = [403, 422]): void
    {
        try {
            $call();
            $this->fail('Unauthorized operation accepted');
        } catch (HttpException $e) {
            $this->assertContains($e->getStatusCode(), $codes);
        } catch (ValidationException $e) {
            $this->assertContains(422, $codes);
        }
    }

    private function revoke(string $permission): void
    {
        $this->actor->role->update(['permissions' => array_values(array_diff($this->actor->role->permissions, [$permission]))]);
        $this->actor->load('role');
    }

    private function unassign(): bool
    {
        match ($this->kind) {
            'orders' => M\OrderPurchaseAssignment::whereKey($this->graph['orders'][0]->id)->update(['owner_id' => $this->graph['owner']->id, 'version' => 2]),
            'support' => $this->graph['case']->update(['assigned_to' => $this->graph['owner']->id]),
            'cn_packages' => config(['cn_warehouse.batch_warehouse_assignments' => [$this->actor->id => []]]),
            'tasks' => $this->graph['task']->update(['delivery_staff_id' => $this->graph['owner']->id]),
            // These native read scopes are permission-wide, not creator/owner assignments.
            'vn_packages', 'vouchers' => null,
        };

        return ! in_array($this->kind, ['vn_packages', 'vouchers'], true);
    }

    #[DataProvider('roles')]
    public function test_assigned_non_owner_preview_send_retry_and_own_context_history(string $role): void
    {
        $this->fixture($role);
        $this->assertNotSame($this->actor->id, $this->graph['orders'][0]->created_by);
        $this->assertNotSame($this->actor->id, $this->graph['orders'][0]->account_manager_id);
        $this->assertSame(0, $this->service->customers($this->actor)->whereKey($this->graph['customers'][0]->id)->count());
        $preview = $this->service->preview($this->actor, $this->draft());
        $key = (string) Str::uuid();
        $sent = $this->service->send($this->actor, $preview['token'], $key);
        $this->assertSame('sent', $sent[0]['status']);
        $this->assertSame($sent[0]['id'], $this->service->send($this->actor, $preview['token'], $key)[0]['id']);
        $this->assertSame([$sent[0]['id']], array_column($this->service->history($this->actor, [])['rows'], 'id'));
    }

    #[DataProvider('roles')]
    public function test_unassigned_or_native_global_scope_is_explicit(string $role): void
    {
        $this->fixture($role);
        if ($this->unassign()) {
            $this->denied(fn () => $this->service->preview($this->actor, $this->draft()), [403]);
        } else {
            // No invented ownership restriction: changing creator does not alter native global read.
            $this->graph[$this->kind === 'vouchers' ? 'voucher' : 'package']->update(['created_by' => $this->graph['owner']->id]);
            $this->assertSame($this->graph['customers'][0]->id, $this->service->preview($this->actor, $this->draft())['recipients'][0]['id']);
        }
    }

    #[DataProvider('roles')]
    public function test_wrong_customer_and_forged_object_ids_are_denied(string $role): void
    {
        $this->fixture($role);
        $other = M\Customer::create(['code' => $this->tag.'-alien', 'name' => 'QA unrelated', 'phone' => '+84900000001', 'status' => 'active']);
        $this->denied(fn () => $this->service->preview($this->actor, array_replace($this->draft(), ['customer_ids' => [$other->id]])), [422]);
        $this->denied(fn () => $this->service->context($this->actor, $this->kind, 2147483647), [403]);
        $foreign = CustomerMessagingFixture::graph($this->graph['owner'], 'F'.substr($this->tag, -8));
        $foreignId = match ($this->kind) {
            'orders' => $foreign['orders'][0]->id, 'support' => $foreign['case']->id,
            'cn_packages' => $foreign['package']->id, 'vn_packages' => $foreign['vp']->id,
            'vouchers' => $foreign['voucher']->id, 'tasks' => $foreign['task']->id,
        };
        $this->denied(fn () => $this->service->preview($this->actor, array_replace($this->draft(), ['context_id' => $foreignId])));
    }

    #[DataProvider('roles')]
    public function test_assignment_or_native_scope_revoked_after_preview_blocks_send(string $role): void
    {
        $this->fixture($role);
        $preview = $this->service->preview($this->actor, $this->draft());
        if (! $this->unassign()) {
            $this->revoke($this->kind === 'vouchers' ? 'payment_vouchers.read' : 'vn_warehouse.read');
        }
        $this->denied(fn () => $this->service->send($this->actor, $preview['token'], (string) Str::uuid()));
        $this->assertSame(0, M\CustomerNotification::where('sent_by', $this->actor->id)->count());
    }

    #[DataProvider('roles')]
    public function test_send_and_type_permissions_are_rechecked(string $role): void
    {
        $this->fixture($role);
        foreach (['customer_notifications.send_'.$this->type, 'customer_notifications.send'] as $permission) {
            $preview = $this->service->preview($this->actor, $this->draft());
            $original = $this->actor->role->permissions;
            $this->revoke($permission);
            try {
                $this->service->send($this->actor, $preview['token'], (string) Str::uuid());
                $this->fail('Revoked permission accepted');
            } catch (ValidationException|HttpException $e) {
                $this->assertTrue(true);
            }
            $this->actor->role->update(['permissions' => $original]);
            $this->actor->load('role');
        }
        $this->assertSame(0, M\CustomerNotification::where('sent_by', $this->actor->id)->count());
    }

    #[DataProvider('roles')]
    public function test_context_does_not_expand_search_bulk_or_other_senders_history(string $role): void
    {
        $this->fixture($role);
        if (in_array('customers.read', $this->actor->role->permissions, true)) {
            $this->assertSame([], $this->service->search($this->actor, $this->tag));
        } else {
            $this->denied(fn () => $this->service->search($this->actor, $this->tag), [403]);
        }
        $this->denied(fn () => $this->service->audience($this->actor, ['status' => 'active']), [403]);
        $notification = M\CustomerNotification::create(['customer_id' => $this->graph['customers'][0]->id, 'sent_by' => $this->graph['owner']->id, 'type' => $this->type, 'title' => 'Other sender', 'body' => 'QA', 'status' => 'sent', 'channel' => 'in_app', 'idempotency_key' => (string) Str::uuid(), 'metadata' => ['context_kind' => $this->kind, 'context_id' => $this->contextId]]);
        $this->assertSame(0, $this->service->history($this->actor, [])['total']);
        $notification->update(['sent_by' => $this->actor->id, 'customer_id' => $this->graph['customers'][1]->id]);
        if ($this->kind === 'tasks') {
            $this->graph['task']->orders()->detach($this->graph['orders'][1]->id);
        }
        $this->assertSame(0, $this->service->history($this->actor, [])['total']);
    }

    #[DataProvider('roles')]
    public function test_graphql_context_preview_and_send_share_authorization_for_both_entry_points(string $role): void
    {
        $this->fixture($role);
        $this->actingAs($this->actor, 'api');
        $this->postJson('/graphql', ['query' => 'query($kind:String!,$id:ID!){customerMessagingContext(kind:$kind,id:$id){customers{id}}}', 'variables' => ['kind' => $this->kind, 'id' => $this->contextId]])->assertOk()->assertJsonMissingPath('errors');
        $prepared = $this->postJson('/graphql', ['query' => 'mutation($input:MessagingInput!){previewCustomerMessage(input:$input){token recipients{id}}}', 'variables' => ['input' => $this->draft()]])->assertOk()->assertJsonMissingPath('errors')->json('data.previewCustomerMessage');
        $this->postJson('/graphql', ['query' => 'mutation($token:String!,$key:String!){sendCustomerMessage(token:$token,key:$key){status}}', 'variables' => ['token' => $prepared['token'], 'key' => (string) Str::uuid()]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.sendCustomerMessage.0.status', 'sent');
    }

    public function test_support_work_assignment_requires_native_department_and_is_revoked_at_send(): void
    {
        $this->fixture('customer_service');
        $this->graph['case']->update(['assigned_to' => $this->graph['owner']->id]);
        $work = M\CaseWorkItem::create(['support_case_id' => $this->contextId, 'department' => 'customer_service', 'assigned_to' => $this->actor->id, 'created_by' => $this->graph['owner']->id, 'kind' => 'investigation', 'title' => 'QA work', 'idempotency_key' => (string) Str::uuid()]);
        $preview = $this->service->preview($this->actor, $this->draft());
        $work->update(['assigned_to' => $this->graph['owner']->id, 'version' => 2]);
        $this->denied(fn () => $this->service->send($this->actor, $preview['token'], (string) Str::uuid()), [403]);
        $work->update(['assigned_to' => $this->actor->id, 'department' => 'accounting']);
        $this->denied(fn () => $this->service->preview($this->actor, $this->draft()), [403]);
    }

    public function test_assignment_version_change_even_with_same_owner_invalidates_preview(): void
    {
        $this->fixture('sales_staff');
        $preview = $this->service->preview($this->actor, $this->draft());
        M\OrderPurchaseAssignment::whereKey($this->contextId)->update(['version' => 2]);
        $this->denied(fn () => $this->service->send($this->actor, $preview['token'], (string) Str::uuid()), [422]);
    }

    public function test_outside_cn_warehouse_is_denied_even_when_actor_created_the_package(): void
    {
        $this->fixture('china_warehouse_staff');
        $preview = $this->service->preview($this->actor, $this->draft());
        $warehouse = M\CnWarehouse::create(['code' => 'W'.substr($this->tag, -8), 'name' => 'QA other warehouse', 'address' => 'QA', 'status' => 'active']);
        $this->graph['package']->update(['warehouse_id' => $warehouse->id]);
        $this->denied(fn () => $this->service->context($this->actor, $this->kind, $this->contextId), [403]);
        $this->denied(fn () => $this->service->send($this->actor, $preview['token'], (string) Str::uuid()), [403]);
    }

    public function test_transaction_reloads_permissions_even_with_a_stale_actor_instance(): void
    {
        $this->fixture('shipping_staff');
        $preview = $this->service->preview($this->actor, $this->draft());
        M\Role::whereKey($this->actor->role_id)->update(['permissions' => []]);
        $result = $this->service->send($this->actor, $preview['token'], (string) Str::uuid());
        $this->assertSame('failed', $result[0]['status']);
        $this->assertSame(0, M\CustomerNotification::where('sent_by', $this->actor->id)->count());
    }

    #[DataProvider('roles')]
    public function test_native_business_read_is_required_at_preview(string $role): void
    {
        $this->fixture($role);
        $permission = LookupCatalog::all()[$this->kind][3];
        $this->revoke($permission);
        $this->denied(fn () => $this->service->preview($this->actor, $this->draft()));
    }

    #[DataProvider('roles')]
    public function test_own_context_history_disappears_after_scope_or_customer_relation_changes(string $role): void
    {
        $this->fixture($role);
        $preview = $this->service->preview($this->actor, $this->draft());
        $this->assertSame('sent', $this->service->send($this->actor, $preview['token'], (string) Str::uuid())[0]['status']);
        $this->assertSame(1, $this->service->history($this->actor, [])['total']);
        if (! $this->unassign()) {
            if ($this->kind === 'vouchers') {
                $this->graph['voucher']->update(['customer_id' => $this->graph['customers'][1]->id]);
            } else {
                $this->graph['package']->update(['order_id' => $this->graph['orders'][1]->id, 'order_tracking_id' => null]);
            }
        }
        $this->assertSame(0, $this->service->history($this->actor, [])['total']);
    }

    public function test_history_does_not_keep_an_old_order_link_after_context_is_rebound_within_same_customer(): void
    {
        $this->fixture('sales_staff');
        $this->kind = 'purchases';
        $this->contextId = $this->graph['purchase']->id;
        $preview = $this->service->preview($this->actor, $this->draft());
        $this->assertSame('sent', $this->service->send($this->actor, $preview['token'], (string) Str::uuid())[0]['status']);
        $this->graph['orders'][1]->update(['customer_id' => $this->graph['customers'][0]->id]);
        $this->graph['purchase']->update(['order_id' => $this->graph['orders'][1]->id]);
        M\OrderPurchaseAssignment::whereKey($this->graph['orders'][0]->id)->update(['owner_id' => $this->graph['owner']->id]);
        M\OrderPurchaseAssignment::create(['order_id' => $this->graph['orders'][1]->id, 'owner_id' => $this->actor->id, 'assigned_by' => $this->graph['owner']->id, 'assigned_at' => now()]);
        $this->assertNotEmpty($this->service->context($this->actor, $this->kind, $this->contextId)['customers']);
        $this->assertSame(0, $this->service->history($this->actor, [])['total']);
    }
}
