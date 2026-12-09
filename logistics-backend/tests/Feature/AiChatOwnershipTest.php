<?php

namespace Tests\Feature;

use App\Models\{Customer, CustomerAccount, Order, PaymentVoucher, SupportCase};
use App\Services\Ai\ChatToolRegistry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiChatOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.ai_chat.database' => ':memory:']);
        \Illuminate\Support\Facades\DB::purge('ai_chat');
        foreach (glob(database_path('chat-migrations/*.php')) as $migration) (require $migration)->up();
    }

    private function account(): CustomerAccount
    {
        $customer = Customer::create(['code' => 'AI'.Str::random(10), 'name' => 'Khách chatbot QA', 'phone' => '+849'.random_int(10000000, 99999999), 'email' => Str::uuid().'@example.test', 'status' => 'active']);
        return CustomerAccount::create(['customer_id' => $customer->id, 'email' => $customer->email, 'phone_e164' => $customer->phone, 'password' => 'Matkhauantoan123', 'status' => 'active', 'email_verified_at' => now()]);
    }

    private function requestFor(CustomerAccount $account): Request
    {
        $request = Request::create('/customer-portal/chat/messages');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $account);
        return $request;
    }

    public function test_order_tool_is_scoped_to_customer_not_model_arguments(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $a = $this->account(); $b = $this->account();
        $own = Order::create(['order_code' => 'AI-'.Str::random(10), 'customer_id' => $a->customer_id, 'status' => 'pending', 'total_amount' => 0]);
        $other = Order::create(['order_code' => 'AI-SECRET-'.Str::random(10), 'customer_id' => $b->customer_id, 'status' => 'pending', 'total_amount' => 0]);
        $tools = app(ChatToolRegistry::class);
        $cards = $tools->execute('get_my_orders', [], $this->requestFor($a), true)['cards'];
        $this->assertStringContainsString($own->order_code, json_encode($cards));
        $this->assertStringNotContainsString($other->order_code, json_encode($cards));
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $tools->execute('get_order_detail', ['code' => $other->order_code], $this->requestFor($a), true);
    }

    public function test_foreign_voucher_cannot_be_read_and_vnd_values_are_exact(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $a = $this->account(); $b = $this->account();
        $own = PaymentVoucher::create(['voucher_code' => 'AI-'.Str::random(10), 'customer_id' => $a->customer_id, 'voucher_type' => 'deposit', 'status' => 'partial_paid', 'total_amount' => 1234567, 'paid_amount' => 234567]);
        $other = PaymentVoucher::create(['voucher_code' => 'AI-'.Str::random(10), 'customer_id' => $b->customer_id, 'voucher_type' => 'deposit', 'status' => 'waiting_payment', 'total_amount' => 9999999, 'paid_amount' => 0]);
        $tools = app(ChatToolRegistry::class);
        $card = $tools->execute('get_payment_detail', ['id' => $own->id], $this->requestFor($a), true)['cards'][0];
        $this->assertSame('1.234.567 ₫', $card['fields']['Tổng tiền']);
        $this->assertSame('1.000.000 ₫', $card['fields']['Còn lại']);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $tools->execute('get_payment_detail', ['id' => $other->id], $this->requestFor($a), true);
    }

    public function test_foreign_support_case_is_not_visible(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $a = $this->account(); $b = $this->account();
        $case = SupportCase::create(['code' => 'AI-'.Str::random(10), 'type' => 'support', 'category' => 'consultation', 'customer_id' => $b->customer_id, 'idempotency_key' => Str::uuid(), 'request_hash' => str_repeat('a', 64), 'title' => 'Riêng tư', 'description' => 'QA fixture', 'status' => 'open']);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(ChatToolRegistry::class)->execute('get_support_case_detail', ['id' => $case->id], $this->requestFor($a), true);
    }

    public function test_handoff_is_an_encrypted_draft_and_not_a_support_case_and_other_account_cannot_open_it(): void
    {
        $this->assertApprovedMysqlTestConnection();
        $a = $this->account(); $b = $this->account();
        $request = $this->requestFor($a); $request->merge(['message' => 'Tôi muốn gửi khiếu nại hàng hư hỏng.']);
        $before = SupportCase::count();
        $result = app(ChatToolRegistry::class)->execute('prepare_support_request', [], $request, true);
        $this->assertSame($before, SupportCase::count());
        parse_str(parse_url($result['cards'][0]['url'], PHP_URL_QUERY), $query);
        $payload = \Illuminate\Support\Facades\DB::connection('ai_chat')->table('ai_handoffs')->value('encrypted_payload');
        $this->assertStringNotContainsString('hư hỏng', $payload);
        $this->actingAs($a, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $a->password)]);
        $this->getJson('/customer-portal/chat/handoffs/'.$query['chat_handoff'])->assertOk()->assertJsonPath('draft.description', 'Tôi muốn gửi khiếu nại hàng hư hỏng.');
        $this->actingAs($b, 'customer')->withSession(['customer_password_fingerprint' => hash('sha256', $b->password)]);
        $this->getJson('/customer-portal/chat/handoffs/'.$query['chat_handoff'])->assertNotFound();
    }

    public function test_private_conversation_history_does_not_cross_accounts(): void
    {
        $a = $this->account(); $b = $this->account();
        $store = app(\App\Services\Ai\ChatHistoryStore::class);
        $id = (string) Str::uuid();
        $store->append($this->requestFor($a), $id, ['id' => $id.'-user', 'role' => 'user', 'text' => 'Thông tin A', 'cards' => []], ['id' => $id, 'role' => 'assistant', 'text' => 'Kết quả riêng A', 'cards' => []]);
        $this->assertCount(2, $store->messages($this->requestFor($a)));
        $this->assertSame([], $store->messages($this->requestFor($b)));
    }
}
