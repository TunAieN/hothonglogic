<?php

namespace Tests\Feature;

use App\Models\CaseResolution;
use App\Models\CaseWorkItem;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\User;
use App\Services\Support\CaseProcedureService;
use App\Services\Support\SupportCaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SupportWithdrawalTest extends TestCase
{
    use DatabaseTransactions;

    private CustomerAccount $customer;

    private SupportCase $case;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $c = Customer::create(['code' => 'QA-WD-'.Str::random(10), 'name' => 'QA withdrawal', 'phone' => '0900000000', 'status' => 'active']);
        $this->customer = CustomerAccount::create(['customer_id' => $c->id, 'email' => Str::uuid().'@example.test', 'phone_e164' => '+849'.random_int(10000000, 99999999), 'password' => Str::random(24), 'status' => 'active']);
        $role = Role::create(['key' => 'qa_wd_'.Str::random(10), 'name' => 'QA withdrawal', 'permissions' => ['all']]);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'department' => 'customer_service', 'status' => 'active']);
        $o = Order::create(['order_code' => 'QA-WD-'.Str::random(10), 'customer_id' => $c->id, 'status' => 'pending', 'total_amount' => 0]);
        $this->case = app(SupportCaseService::class)->create(['type' => 'support', 'category' => 'consultation', 'title' => 'QA withdrawal request', 'description' => 'QA source must be preserved', 'order_id' => $o->id, 'idempotency_key' => (string) Str::uuid()], null, $c->id, $this->customer->id);
        $this->actingAs($this->customer, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $this->customer->password)]);
    }

    private function input(): array
    {
        return ['version' => $this->case->fresh()->version, 'reason' => 'QA no longer needs investigation', 'idempotency_key' => (string) Str::uuid()];
    }

    private function url(): string
    {
        return '/customer-portal/support-cases/'.$this->case->id.'/withdraw';
    }

    public static function stages(): array
    {
        return [['open'], ['verifying'], ['waiting_customer'], ['pending_approval']];
    }

    #[DataProvider('stages')]
    public function test_owned_request_withdraws_once_without_changing_order_or_money(string $stage): void
    {
        $this->case->update(['status' => $stage]);
        $original = $this->case->order->getAttributes();
        $balance = DB::table('customer_balance_ledgers')->where('customer_id', $this->customer->customer_id)->get()->toJson();
        $body = $this->input();
        $this->postJson($this->url(), $body)->assertOk()->assertJsonPath('case.status', 'closed')->assertJsonPath('case.withdrawal.withdrawn', true);
        $this->postJson($this->url(), $body)->assertOk();
        $this->assertSame(1, $this->case->actions()->where('action', 'customer_withdrawn')->count());
        $event = $this->case->actions()->where('action', 'customer_withdrawn')->first();
        $this->assertSame($this->customer->id, $event->customer_account_id);
        $this->assertNull($event->user_id);
        $this->assertSame($original, $this->case->order->fresh()->getAttributes());
        $this->assertSame($balance, DB::table('customer_balance_ledgers')->where('customer_id', $this->customer->customer_id)->get()->toJson());
        $this->postJson($this->url(), [...$body, 'reason' => 'Changed reason'])->assertConflict();
        $this->getJson('/customer-portal/support-cases')->assertOk()->assertJsonPath('data.0.withdrawal.withdrawn', true);
    }

    public function test_waiting_work_stops_and_completed_results_and_evidence_are_retained(): void
    {
        $this->case->update(['status' => 'verifying', 'assigned_to' => $this->admin->id]);
        $file = $this->case->attachments()->create(['path' => 'qa/proof.png', 'name' => 'QA evidence', 'mime' => 'image/png', 'size' => 10, 'internal' => true, 'user_id' => $this->admin->id]);
        $pending = $this->work('shop_verification', 'waiting_shop', ['result' => 'Original draft', 'evidence_attachment_id' => $file->id, 'details' => ['conclusion' => 'Original report']]);
        $done = $this->work('warehouse_verification', 'completed', ['result' => 'Original final', 'evidence_attachment_id' => $file->id]);
        $before = $done->fresh()->getAttributes();
        $this->postJson($this->url(), $this->input())->assertOk();
        $pending->refresh();
        $this->assertSame('rejected', $pending->status);
        $this->assertSame($file->id, $pending->evidence_attachment_id);
        $this->assertStringContainsString('Original draft', $pending->result);
        $this->assertSame('Original report', $pending->details['conclusion']);
        $this->assertSame($before, $done->fresh()->getAttributes());
        $this->assertDatabaseHas('case_attachments', ['id' => $file->id]);
        $this->assertSame(1, $this->case->actions()->where('action', 'work_withdrawn')->count());
    }

    private function work(string $kind, string $status, array $extra = []): CaseWorkItem
    {
        return CaseWorkItem::create(['support_case_id' => $this->case->id, 'kind' => $kind, 'department' => 'sales', 'title' => 'QA verification', 'status' => $status, 'required' => true, 'created_by' => $this->admin->id, 'idempotency_key' => (string) Str::uuid(), ...$extra]);
    }

    public static function refunds(): array
    {
        return [['proposed', true], ['reviewed', true], ['approved', false], ['executed', false], ['reconciled', false]];
    }

    #[DataProvider('refunds')]
    public function test_financial_reservations_stop_before_approval_but_never_reverse_approved_or_posted_funds(string $status, bool $allowed): void
    {
        $f = RefundRequest::create(['support_case_id' => $this->case->id, 'amount_vnd' => 300000, 'deduction_vnd' => 200000, 'reason' => 'QA financial fixture', 'status' => $status, 'settlement_method' => 'wallet', 'source_type' => 'receipt', 'proposed_by' => $this->admin->id, 'approved_by' => $allowed ? null : $this->admin->id, 'idempotency_key' => (string) Str::uuid()]);
        $before = $f->fresh()->getAttributes();
        $r = $this->postJson($this->url(), $this->input());
        if ($allowed) {
            $r->assertOk();
            $this->assertSame('rejected', $f->fresh()->status);
            $this->assertSame(300000, $f->fresh()->amount_vnd);
        } else {
            $r->assertUnprocessable();
            $this->assertSame($before, $f->fresh()->getAttributes());
            $this->assertSame('open', $this->case->fresh()->status);
        }
    }

    public function test_goods_execution_stale_payload_foreign_owner_and_closed_case_are_denied(): void
    {
        $w = $this->work('return', 'pending');
        $this->postJson($this->url(), $this->input())->assertUnprocessable();
        $this->assertSame('pending', $w->fresh()->status);
        $this->postJson($this->url(), [...$this->input(), 'version' => 999])->assertConflict();
        $this->postJson($this->url(), [...$this->input(), 'actor_user_id' => $this->admin->id])->assertUnprocessable();
        $other = Customer::create(['code' => 'QA-OTHER-'.Str::random(10), 'name' => 'QA other', 'phone' => '0900000001', 'status' => 'active']);
        $this->case->update(['customer_id' => $other->id]);
        $this->postJson($this->url(), $this->input())->assertNotFound();
        $this->case->update(['customer_id' => $this->customer->customer_id, 'status' => 'closed']);
        $this->postJson($this->url(), $this->input())->assertUnprocessable();
    }

    public function test_approved_resolution_prevents_withdrawal(): void
    {
        $a = $this->case->attachments()->create(['path' => 'qa/proof.png', 'name' => 'QA', 'mime' => 'image/png', 'size' => 10, 'internal' => true]);
        CaseResolution::create(['support_case_id' => $this->case->id, 'root_cause' => 'customer_request', 'responsible_party' => 'customer', 'plan' => 'explain', 'findings' => 'QA approved plan', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $a->id, 'proposed_by' => $this->admin->id, 'approved_by' => $this->admin->id]);
        $this->postJson($this->url(), $this->input())->assertUnprocessable();
    }

    public function test_new_and_legacy_tracking_mismatch_labels_and_filters_do_not_rewrite_source(): void
    {
        foreach (['cn_warehouse:987654', 'incident:cn_warehouse:tracking_mismatch:987654'] as $i => $source) {
            $c = SupportCase::create(['code' => 'QA-MISMATCH-'.Str::random(9), 'type' => 'cn_warehouse', 'category' => 'tracking_mismatch', 'title' => 'QA mismatch', 'description' => 'QA source marker', 'request_hash' => hash('sha256', $source), 'source_key' => $source, 'customer_id' => $this->customer->customer_id, 'idempotency_key' => (string) Str::uuid()]);
            $before = $c->fresh()->getAttributes();
            if ($i === 0) {
                $this->getJson('/customer-portal/support-cases/'.$c->id)->assertOk()->assertJsonPath('case.group', 'tracking_mismatch')->assertJsonPath('case.group_label', 'Sai mã vận đơn / nhận nhầm kiện');
            }$this->actingAs($this->admin, 'api')->getJson('/api/incident-management?category=tracking_mismatch')->assertOk()->assertJsonPath('data.0.group', 'tracking_mismatch');
            $this->assertSame($before, $c->fresh()->getAttributes());
        }
    }

    public function test_reopening_does_not_reuse_stopped_work_as_verified_financial_basis(): void
    {
        $this->case->update(['type' => 'cancel', 'category' => 'cancel', 'status' => 'verifying']);
        $this->case->order->update(['status' => 'purchasing']);
        $file = $this->case->attachments()->create(['path' => 'qa/proof.png', 'name' => 'QA', 'mime' => 'image/png', 'size' => 10, 'internal' => true]);
        $this->work('shop_verification', 'waiting_shop', ['result' => 'Unfinished shop verification', 'evidence_attachment_id' => $file->id]);
        $this->postJson($this->url(), $this->input())->assertOk();
        $this->actingAs($this->admin, 'api')->postJson('/api/support-cases/'.$this->case->id.'/reopen', ['version' => $this->case->fresh()->version, 'reason' => 'QA customer supplied new information', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->assertFalse(app(CaseProcedureService::class)->verificationComplete($this->case->fresh(), 'purchased'));
        $this->getJson('/api/customer-support/'.$this->case->id)->assertOk()->assertJsonPath('case.investigation.procedure.verification_complete', false)->assertJsonPath('case.withdrawal.withdrawn', false);
        $this->postJson('/api/support-cases/'.$this->case->id.'/resolution', ['action' => 'propose', 'version' => 0, 'root_cause' => 'shop_cancel_accepted', 'responsible_party' => 'customer', 'plan' => 'cancel', 'findings' => 'QA must obtain fresh shop verification', 'compensation_limit_vnd' => 0, 'evidence_attachment_id' => $file->id])->assertUnprocessable();
    }

    public function test_old_withdrawal_retry_cannot_report_success_or_close_a_reopened_request(): void
    {
        $body = $this->input();
        $this->postJson($this->url(), $body)->assertOk();
        $this->actingAs($this->admin, 'api')->postJson('/api/support-cases/'.$this->case->id.'/reopen', ['version' => $this->case->fresh()->version, 'reason' => 'QA newly supplied evidence requires fresh investigation', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $this->actingAs($this->customer, 'customer')->postJson($this->url(), $body)->assertConflict();
        $this->assertSame('verifying', $this->case->fresh()->status);
        $this->assertSame(1, $this->case->actions()->where('action', 'customer_withdrawn')->count());
    }
}
