<?php

namespace Tests\Feature;

use App\Services\Ai\ChatToolRegistry;
use App\Services\Ai\PurchaseIntent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiChatStaffPurchaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ai_chat.enabled' => true, 'ai_chat.public_enabled' => true, 'ai_chat.key' => 'mock-only', 'ai_chat.semantic_enabled' => false, 'database.connections.ai_chat.database' => ':memory:']);
        DB::purge('ai_chat');
        foreach (glob(database_path('chat-migrations/*.php')) as $migration) (require $migration)->up();
        Http::preventStrayRequests();
    }

    public static function questions(): array
    {
        $groups = [
            'staff_purchase' => ['Tôi không muốn tự đặt, tôi muốn nhờ nhân viên của bạn đặt.', 'Tôi không muốn tự đặt.', 'Tôi không biết đặt hàng.', 'Có nhân viên đặt giúp không?', 'Bên bạn mua hộ luôn được không?', 'Tôi gửi link rồi bên bạn đặt giúp nhé.', 'Tôi chỉ muốn gửi ảnh cho nhân viên.', 'Tôi không muốn dùng Extension.', 'Nhờ bên bạn mua giúp.', 'Tôi không cần hướng dẫn, tôi cần nhân viên hỗ trợ.', 'toi ko muon tu dat', 'co nv dat dum ko', 'nho ben ban mua gium', 'toi khongg biet datt hang', 'nv datj giup em', 'Tôi muốn nhân viên tạo đơn hộ.', 'Nhờ nhân viên mua giúp, tôi chưa có link.', 'Nhân viên tạo đơn giúp, màu đỏ size M 2 cái'],
            'contacts' => ['Tôi muốn gặp người thật.', 'Tôi muốn liên hệ trực tiếp nhân viên.', 'Cho tôi liên hệ Zalo', 'Tôi muốn nói chuyện với nhân viên'],
            'purchase' => ['Tôi muốn tự đặt hàng.', 'Hướng dẫn cách đặt hàng', 'Tôi không cần nhân viên, tôi muốn tự đặt', 'Cách tạo yêu cầu mua hộ'],
            'purchase_consultation' => ['Tôi cần tư vấn trước khi đặt.', 'Tôi chưa biết mua gì, cần tư vấn'],
            'product_selection' => ['Tôi cần hỗ trợ chọn sản phẩm.', 'Tìm sản phẩm giúp tôi'],
            'purchase_quote' => ['Tôi cần báo giá.', 'Nhân viên báo giá giúp tôi'],
            'staff_purchase_payments' => ['Nhân viên đặt giúp có được miễn cọc?', 'Nhân viên tạo đơn thì thanh toán thế nào?', 'Nhân viên đặt giúp, tôi muốn nhận hàng rồi trả tiền.', 'Nhân viên tạo hộ có COD không?'],
            'staff_purchase_delivery' => ['Nhân viên đặt giúp vận chuyển nhanh hay thường?', 'Nhờ nhân viên mua hộ giao tận nơi', 'Nhờ nhân viên mua hộ nhận tại kho'],
            'staff_purchase_tracking' => ['Nhân viên tạo xong tôi theo dõi ở đâu?'],
        ];
        $rows = [];
        foreach ($groups as $topic => $questions) foreach ($questions as $question) $rows[$question] = [$question, $topic];
        return $rows;
    }

    #[DataProvider('questions')]
    public function test_public_http_answer_is_grounded_and_has_next_action(string $question, string $topic): void
    {
        $this->assertSame($topic, app(PurchaseIntent::class)->resolve($question, [])['topic']);
        $reply = $this->postJson('/customer-portal/public-chat/messages', ['message' => $question, 'request_id' => (string) Str::uuid()])->assertOk()->json('message');
        $this->assertNotEmpty($reply['text']);
        $this->assertNotEmpty($reply['cards']);
        if ($topic !== 'purchase') {
            $urls = array_column($reply['cards'], 'url');
            $this->assertContains(config('ai_chat.support_channels.zalo'), $urls);
            $this->assertContains(config('ai_chat.support_channels.telegram'), $urls);
            $this->assertNotContains('/tai-khoan/tao-don', $urls);
            $this->assertStringNotContainsString('Mở Tạo yêu cầu', $reply['text']);
        }
        Http::assertNothingSent(); // Also proves provider outages cannot reverse an explicit preference.
    }

    public function test_multiturn_http_switches_both_directions_and_reuses_product_details(): void
    {
        $send = fn ($q) => $this->postJson('/customer-portal/public-chat/messages', ['message' => $q, 'request_id' => (string) Str::uuid()])->assertOk()->json('message');
        $send('Tôi muốn tự đặt hàng');
        $reply = $send('Tôi không muốn tự đặt, nhờ nhân viên đặt giúp. https://item.taobao.com/item.htm?id=123 màu đỏ size M 2 cái');
        $this->assertStringContainsString('Bạn đã gửi link', $reply['text']);
        $this->assertStringNotContainsString('bao nhiêu sản phẩm?', $reply['text']);
        $this->assertStringNotContainsString('kích thước nào?', $reply['text']);
        $this->assertStringContainsString('chính sách hiện tại', $send('Tôi nhận hàng rồi thanh toán được không?')['text']);
        $this->assertStringContainsString('nhanh hoặc thường', $send('Vận chuyển nhanh hay thường?')['text']);
        $this->assertStringContainsString('Đơn hàng của tôi', $send('Theo dõi sau khi tạo xong ở đâu?')['text']);
        $this->assertStringContainsString('Bạn đã gửi link', $send('Nhờ báo giá trước nhé')['text']);
        $reply = $send('Giờ tôi muốn tự đặt');
        $this->assertStringContainsString('Chọn đúng', $reply['text']);
        $reply = $send('Tôi không muốn dùng Extension');
        $this->assertStringContainsString('không cần tự tạo đơn', $reply['text']);
        Http::assertNothingSent();
    }

    public function test_staff_context_does_not_replace_private_lookups_or_unrelated_topics(): void
    {
        $history = [['role' => 'user', 'text' => 'Nhờ nhân viên đặt giúp', 'cards' => []]];
        foreach (['Tra cứu đơn STAFF-123', 'Số dư ví của tôi', 'Đơn đó đã thanh toán chưa?', 'Tôi muốn hủy đơn ORD-123', 'Tôi quên mật khẩu', 'Xin chào', 'Tôi có được COD không?', 'Tôi có đủ điều kiện trả sau?', 'Tôi còn phải thanh toán bao nhiêu?'] as $q) $this->assertNull(app(PurchaseIntent::class)->resolve($q, $history), $q);
        $this->assertSame('purchase', app(PurchaseIntent::class)->resolve('Tôi không cần nhân viên, tôi tự đặt', $history)['topic']);
    }

    public function test_account_eligibility_followup_still_requires_authenticated_tool(): void
    {
        $this->postJson('/customer-portal/public-chat/messages', ['message' => 'Nhờ nhân viên đặt giúp', 'request_id' => (string) Str::uuid()])->assertOk();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => 'get_collection_eligibility', 'args' => new \stdClass]]]]]]])]);
        $this->postJson('/customer-portal/public-chat/messages', ['message' => 'Tôi có được COD không?', 'request_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('message.cards.0.type', 'login');
        Http::assertSentCount(1);
    }

    public function test_tool_cannot_route_staff_preference_back_to_customer_cart(): void
    {
        $r = Request::create('/', 'POST', ['message' => 'Tôi không muốn tự đặt']);
        $reply = app(ChatToolRegistry::class)->execute('get_public_guidance', ['topic' => 'cart', 'route' => 'purchase'], $r, false);
        $this->assertStringContainsString('không cần tự tạo đơn', $reply['text']);
        config(['business.writes_enabled' => false, 'ai_chat.support_channels' => ['zalo' => 'https://fake.invalid']]);
        $reply = app(ChatToolRegistry::class)->execute('get_public_guidance', ['topic' => 'staff_purchase'], $r, false);
        $this->assertStringContainsString('tạm khóa', $reply['text']);
        $this->assertSame(['/#ho-tro'], array_column($reply['cards'], 'url'));
    }
}
