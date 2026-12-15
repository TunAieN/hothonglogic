<?php

namespace Tests\Feature;

use App\Http\Controllers\PublicPricingController;
use App\Services\Ai\ChatOrchestrator;
use App\Services\Ai\ChatToolRegistry;
use App\Services\Ai\CustomerAdvice;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiChatAdviceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertApprovedMysqlTestConnection();
        config(['ai_chat.enabled' => true, 'ai_chat.public_enabled' => true, 'ai_chat.key' => 'mock-only', 'ai_chat.semantic_enabled' => false, 'database.connections.ai_chat.database' => ':memory:']);
        DB::purge('ai_chat');
        foreach (glob(database_path('chat-migrations/*.php')) as $migration) {
            (require $migration)->up();
        }
        Http::preventStrayRequests();
    }

    private function catalogue(string $status = 'available'): array
    {
        return ['exchange_rate' => ['rate' => '4006.0000', 'updated_at' => '2026-12-07T06:19:17+00:00'], 'options' => [],
            'purchase_fee' => ['status' => $status, 'card' => ['effective_from' => '2026-12-01T00:00:00+07:00'],
                'details' => [['amount_from_vnd' => 0, 'amount_to_vnd' => 999999, 'percentage' => '3.5000'], ['amount_from_vnd' => 1000000, 'amount_to_vnd' => null, 'percentage' => '2.0000']]]];
    }

    private function pricingSource(string $status = 'available'): void
    {
        $controller = \Mockery::mock(app(PublicPricingController::class));
        $controller->shouldReceive('index')->once()->andReturn(response()->json($this->catalogue($status)));
        $this->app->instance(PublicPricingController::class, $controller);
    }

    public static function costQuestions(): array
    {
        return array_map(fn ($q) => [$q], ['Chi phí như nào?', 'chi phi nhu nao', 'Phí bên mình bao nhiêu?', 'Shop tính phí sao?', 'Hỏi về phí dịch vụ']);
    }

    #[DataProvider('costQuestions')]
    public function test_general_cost_answer_has_all_components_live_policy_and_next_step(string $question): void
    {
        $this->pricingSource();
        $reply = $this->postJson('/customer-portal/public-chat/messages', ['message' => $question, 'request_id' => (string) Str::uuid()])->assertOk()->json('message');
        foreach (['Tiền hàng', 'Phí mua hộ', 'nội địa Trung Quốc', 'Trung Quốc – Việt Nam', 'Giao hàng tại Việt Nam', 'Dịch vụ bổ sung', 'không phải phí cộng thêm', 'mua hộ hay ký gửi'] as $term) {
            $this->assertStringContainsString($term, $reply['text']);
        }
        $json = json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['3,5%', '2%', '1 CNY = 4.006 VNĐ', '13:19 - 07/12/2026'] as $term) {
            $this->assertStringContainsString($term, $json);
        }
        foreach (['HALF_UP', '4006.0000', 'T06:19:17', 'partner', 'SQL'] as $term) {
            $this->assertStringNotContainsString($term, $json);
        }
        Http::assertNothingSent();
    }

    public function test_disabled_policy_never_exposes_inactive_rates(): void
    {
        $this->pricingSource('disabled');
        $reply = $this->postJson('/customer-portal/public-chat/messages', ['message' => 'Mua hộ mất bao nhiêu phần trăm?', 'request_id' => (string) Str::uuid()])->assertOk();
        $this->assertStringContainsString('chưa được kích hoạt', json_encode($reply->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $reply->assertDontSee('3,5%')->assertDontSee('HALF_UP');
        Http::assertNothingSent();
    }

    public function test_unavailable_pricing_source_has_readable_answer_without_fabricated_rate(): void
    {
        $controller = \Mockery::mock(app(PublicPricingController::class));
        $controller->shouldReceive('index')->once()->andThrow(new \RuntimeException('SQL private server configuration'));
        $this->app->instance(PublicPricingController::class, $controller);
        $this->postJson('/customer-portal/public-chat/messages', ['message' => 'Chi phí như nào?', 'request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('message.text', fn ($text) => str_contains($text, 'chưa thể báo mức phí'))->assertDontSee('SQL')->assertDontSee('configuration');
        Http::assertNothingSent();
    }

    public function test_financial_formatting_is_exact_and_source_offsets_are_respected(): void
    {
        $advice = app(CustomerAdvice::class);
        $this->assertSame('9.007.199.254.740.993,1234', $advice->number('9007199254740993.1234'));
        $this->assertSame($advice->date('2026-12-07T06:19:17Z'), $advice->date('2026-12-07T13:19:17+07:00'));
        foreach (['100 tệ về Việt Nam hết bao nhiêu?', 'thế 2kg thì sao', 'Xem phí phiếu PV-OTHER', 'Công nợ của tôi'] as $q) {
            $this->assertFalse($advice->pricingQuestion($q));
        }
    }

    public function test_short_procedures_answer_with_grounded_advice_even_when_provider_is_down(): void
    {
        foreach (['T đặt hàng kiểu gì?' => 'Chọn đúng', 'Sao thanh toán rồi vẫn chưa cập nhật?' => 'chuyển lại', 'Hàng bị thiếu thì làm sao?' => 'bằng chứng', 'Đặt cọc là gì?' => 'phí cộng thêm'] as $q => $expected) {
            $this->postJson('/customer-portal/public-chat/messages', ['message' => $q, 'request_id' => (string) Str::uuid()])->assertOk()->assertJsonPath('message.text', fn ($text) => str_contains($text, $expected))->assertDontSee('HALF_UP');
        }
        Http::assertNothingSent();
    }

    public function test_locked_business_capability_does_not_instruct_customer_to_submit_requests(): void
    {
        config(['business.writes_enabled' => false]);
        $r = Request::create('/customer-portal/public-chat/messages');
        $r->setLaravelSession(app('session.store'));
        $reply = app(ChatToolRegistry::class)->execute('get_public_guidance', ['topic' => 'purchase'], $r, false);
        $this->assertStringContainsString('tạm khóa', $reply['text']);
        $this->assertSame('/#ho-tro', $reply['cards'][0]['url']);
    }

    public function test_multiturn_quote_uses_previous_service_route_and_engine_result_without_duplicate_deposit(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => 'estimate_shipping_cost', 'args' => ['service_type' => 'consignment', 'weight_kg' => 2, 'service_id' => 7, 'route_id' => 8, 'warehouse_id' => 9, 'delivery_method' => 'pickup']]]]]]]])]);
        $controller = \Mockery::mock(app(PublicPricingController::class));
        $controller->shouldReceive('estimate')->once()->with(\Mockery::on(fn ($r) => $r->input('weight_kg') === 2 && $r->input('route_id') === 8 && $r->input('service_type') === 'consignment'))->andReturn(response()->json(['lines' => [['code' => 'freight', 'label' => 'Cước vận chuyển', 'amount_vnd' => 17707]], 'known_total_vnd' => 17707, 'missing' => ['Phụ phí cần xác nhận'], 'chargeable_weight' => '2.000']));
        $this->app->instance(PublicPricingController::class, $controller);
        $r = Request::create('/customer-portal/public-chat/messages', 'POST', ['message' => 'thế 2kg thì sao']);
        $r->setLaravelSession(app('session.store'));
        $reply = app(ChatOrchestrator::class)->reply('thế 2kg thì sao', [['role' => 'user', 'text' => 'Tôi ký gửi, tuyến đã chọn, nhận tại kho.', 'cards' => []]], $r, false, 'qa-context');
        $this->assertSame('17.707 ₫', $reply['cards'][0]['fields']['Cước vận chuyển']);
        $this->assertSame('17.707 ₫', $reply['cards'][0]['fields']['Tạm tính các khoản đã biết']);
        $this->assertStringNotContainsString('Đặt cọc', json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Tôi ký gửi'));
    }

    public static function originalCorpusCases(): array
    {
        $rows = array_map(fn ($line) => json_decode($line, true), file(dirname(__DIR__, 3).'/docs/chatbot-advice-20261212/VietTrung_200_updated.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $selected = [];
        foreach ($rows as $row) {
            if (isset($row['mock_regression'])) {
                $selected[$row['id']] = [$row['question_template'], $row['mock_regression']];
            }
        }

        return $selected;
    }

    #[DataProvider('originalCorpusCases')]
    public function test_updated_original_corpus_customer_answer_contract_with_mocked_provider(string $question, array $expected): void
    {
        $this->pricingSource();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $expected['tool'], 'args' => $expected['args'] ?: new \stdClass]]]]]]])]);
        $reply = $this->postJson('/customer-portal/public-chat/messages', ['message' => $question, 'request_id' => (string) Str::uuid()])->assertOk()->json('message');
        $visible = json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ($expected['required_terms'] as $term) {
            $this->assertStringContainsString($term, $visible);
        }
        foreach (['HALF_UP', '4006.0000', 'T06:19:17'] as $term) {
            $this->assertStringNotContainsString($term, $visible);
        }
    }
}
