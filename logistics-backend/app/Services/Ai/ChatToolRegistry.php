<?php

namespace App\Services\Ai;

use App\Http\Controllers\CustomerFinanceController;
use App\Http\Controllers\CustomerLogisticsController;
use App\Http\Controllers\CustomerPaymentCollectionController;
use App\Http\Controllers\CustomerPurchaseController;
use App\Http\Controllers\PublicPricingController;
use App\Http\Controllers\SupportCaseController;
use App\Models\CustomerPaymentIntent;
use App\Models\Order;
use App\Models\PaymentVoucher;
use App\Models\SupportCase;
use App\Services\Customer\CustomerLogisticsService;
use App\Services\Orders\ChinaPurchaseShipping;
use App\Services\Payments\CustomerFinanceService;
use App\Services\Shipping\CrossBorderWeight;
use App\Services\Shipping\GhnTaskStagingLabel;
use App\Services\Support\CancellationEligibility;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ChatToolRegistry
{
    private const TOOLS = [
        'get_my_orders' => 'Liệt kê tối đa 5 đơn gần đây. group=complete nếu hỏi đơn đã giao/hoàn tất; processing nếu hỏi đang xử lý. reference=latest lấy đơn gần nhất. Bao gồm số kiện và vị trí đã xác nhận. Không tự chọn một đơn khi khách chưa chỉ rõ.',
        'get_order_detail' => 'Tra cứu đơn theo mã đơn chính xác (code).',
        'get_order_financials' => 'Số tiền đã lập phiếu, đã trả và còn lại theo mã đơn (code/reference). Phân biệt tiền hàng với tổng chi phí cuối chưa chốt; chỉ lấy chứng từ của đúng đơn và khách.',
        'get_order_history' => 'Lịch sử đơn theo mã đơn (code).',
        'get_order_shipments' => 'Các kiện và vận đơn thuộc mã đơn (code).',
        'track_shipment' => 'Tra cứu mã vận đơn hoặc mã đơn (code).',
        'get_package_detail' => 'Tra cứu kiện bằng mã vận đơn (code), ID nếu khách đã biết, hoặc reference=last.',
        'get_my_packages' => 'Các kiện thuộc khách. code=mã đơn để giới hạn đúng đơn, reference=last nếu nói đơn đó; not_in_vietnam=true để lọc chưa về Việt Nam.',
        'get_shipping_timeline' => 'Hành trình vận đơn (code).',
        'get_wallet_balance' => 'Xem số dư ví đã đối soát.',
        'get_payment_methods' => 'Đọc khả năng thanh toán đang bật và phân biệt ví, QR SePay với COD/trả sau theo từng phiếu.',
        'get_outstanding_balance' => 'Xem công nợ hiện tại.',
        'get_payment_vouchers' => 'Liệt kê phiếu gần đây; unpaid=true cho phiếu chưa hoàn tất. reference=latest nếu chỉ muốn phiếu gần nhất.',
        'get_payment_detail' => 'Chi tiết số tiền và từng dòng phí theo mã phiếu (code) hoặc reference=last/latest. Không bắt khách biết ID.',
        'get_payment_status' => 'Trạng thái giao dịch SePay theo mã tham chiếu (code).',
        'get_collection_eligibility' => 'Quyền COD/trả sau/giao nhận hiện hành. Dùng mã phiếu (code) hoặc reference=last/latest. Nếu chưa chọn phiếu, trả khả năng tài khoản và các mã phiếu để khách chọn. Không cấp quyền.',
        'get_my_support_cases' => 'Xem các yêu cầu hỗ trợ của khách.',
        'get_support_case_detail' => 'Đọc tiến độ và tình trạng hoàn tiền của hồ sơ theo mã (code) hoặc reference=last/latest, không thực hiện hoàn.',
        'get_support_request_options' => 'Xem lựa chọn hỗ trợ hiện tại.',
        'get_cancellation_eligibility' => 'Kiểm tra điều kiện yêu cầu hủy theo mã đơn (code); không thực hiện hủy.',
        'prepare_support_request' => 'Mở form hỗ trợ để khách tự xem lại và xác nhận. Không gửi yêu cầu.',
        'get_shipping_options' => 'Đọc các tuyến và phương thức vận chuyển công khai hiện đang bật. Không tự đoán ID tuyến.',
        'estimate_shipping_cost' => 'Tính giá bằng pricing engine. Cần service_type, weight_kg, delivery_method; khi mua hộ cần product_price_cny, quantity; dùng ID tuyến từ get_shipping_options.',
        'get_pricing_policy' => 'Tư vấn tổng quan đủ các khoản phí mua hộ/ký gửi, bảng phí mua hộ đang bật và tỷ giá. Dùng khi hỏi Chi phí như nào, phí bên mình bao nhiêu, shop tính phí sao. Đọc cân tính phí, tỷ giá/mốc cập nhật, phí công khai kể cả chưa có tuyến. Có thể truyền weight_kg và actual_length/actual_width/actual_height (cm) để tính cân quy đổi bằng engine, không phải báo giá tiền.',
        'get_public_guidance' => 'Hướng dẫn công khai đã xác minh, liên kết thao tác và kênh hỗ trợ. topic: account_access, cart, address, purchase, warehouse, delivery, payments, support, refunds, contacts, extension, staff_purchase, staff_purchase_payments, staff_purchase_delivery, staff_purchase_tracking, product_selection, purchase_quote, purchase_consultation. Dùng staff_purchase khi khách nhờ nhân viên đặt hộ hoặc từ chối tự đặt/Extension. Không dùng để trả số liệu tài khoản.',
    ];

    public function declarations(): array
    {
        $all = collect(self::TOOLS)->map(fn ($description, $name) => [
            'name' => $name, 'description' => $description,
            'parameters' => ['type' => 'OBJECT', 'properties' => $name === 'estimate_shipping_cost' ? [
                'service_type' => ['type' => 'STRING', 'enum' => ['purchase', 'consignment']],
                'weight_kg' => ['type' => 'NUMBER'], 'product_price_cny' => ['type' => 'NUMBER'], 'quantity' => ['type' => 'INTEGER'],
                'service_id' => ['type' => 'INTEGER'], 'route_id' => ['type' => 'INTEGER'], 'warehouse_id' => ['type' => 'INTEGER'],
                'delivery_method' => ['type' => 'STRING', 'enum' => ['pickup', 'delivery']],
                'measurement_mode' => ['type' => 'STRING', 'enum' => ['weight', 'dimensions']],
                'actual_length' => ['type' => 'NUMBER'], 'actual_width' => ['type' => 'NUMBER'], 'actual_height' => ['type' => 'NUMBER'],
            ] : ['code' => ['type' => 'STRING', 'description' => 'Mã khách cung cấp; không tự đoán.'], 'id' => ['type' => 'INTEGER', 'description' => 'Chỉ dùng nếu khách đã cung cấp ID.'], 'reference' => ['type' => 'STRING', 'enum' => ['last', 'latest']], 'topic' => ['type' => 'STRING'], 'unpaid' => ['type' => 'BOOLEAN'], 'not_in_vietnam' => ['type' => 'BOOLEAN']] + ($name === 'get_my_orders' ? ['group' => ['type' => 'STRING', 'enum' => ['processing', 'shipping', 'complete', 'issue', 'payment']]] : [])],
        ])->values()->all();
        foreach ($all as &$tool) {
            $base = ['code' => ['type' => 'STRING', 'description' => 'Mã khách cung cấp, không đoán hoặc thay bằng ID.'], 'reference' => ['type' => 'STRING', 'enum' => ['last', 'latest']]];
            if (in_array($tool['name'], ['get_wallet_balance', 'get_outstanding_balance', 'get_payment_methods', 'get_support_request_options', 'get_shipping_options'])) {
                $tool['parameters']['properties'] = new \stdClass;
            } elseif ($tool['name'] !== 'estimate_shipping_cost') {
                $tool['parameters']['properties'] = $base;
            }
            if ($tool['name'] === 'get_my_orders') {
                $tool['parameters']['properties'] = ['group' => ['type' => 'STRING', 'enum' => ['processing', 'shipping', 'complete', 'issue', 'payment']], 'reference' => $base['reference']];
            }
            if ($tool['name'] === 'get_my_packages') {
                $tool['parameters']['properties']['not_in_vietnam'] = ['type' => 'BOOLEAN'];
            }
            if ($tool['name'] === 'get_payment_vouchers') {
                $tool['parameters']['properties'] = ['unpaid' => ['type' => 'BOOLEAN'], 'reference' => $base['reference']];
            }
            if ($tool['name'] === 'get_pricing_policy') {
                $tool['parameters']['properties'] = ['weight_kg' => ['type' => 'NUMBER'], 'actual_length' => ['type' => 'NUMBER'], 'actual_width' => ['type' => 'NUMBER'], 'actual_height' => ['type' => 'NUMBER']];
            }
            if ($tool['name'] === 'get_public_guidance') {
                $tool['parameters']['properties'] = ['topic' => ['type' => 'STRING', 'enum' => ['navigation', 'services', 'account_access', 'cart', 'address', 'purchase', 'warehouse', 'delivery', 'payments', 'support', 'refunds', 'contacts', 'extension', 'staff_purchase', 'staff_purchase_payments', 'staff_purchase_delivery', 'staff_purchase_tracking', 'product_selection', 'purchase_quote', 'purchase_consultation']], 'route' => ['type' => 'STRING', 'enum' => array_keys(ChatRoutes::URLS), 'description' => 'Action ID: orders=quản lý đơn đã đặt, tracking=kiện/vận đơn, purchase=tạo yêu cầu mua hộ, cart=giỏ/bản nháp, wallet=số dư/giao dịch, payments=phiếu, addresses=sổ địa chỉ, password_recovery=quên mật khẩu, support_create=yêu cầu mới. Không truyền URL.'], 'passages' => ['type' => 'ARRAY', 'items' => ['type' => 'INTEGER'], 'description' => 'Chỉ số đoạn trong tài liệu được cung cấp. Chọn phần liên quan; không tự viết chính sách.']];
            }
        }
        foreach ($all as &$tool) {
            if ($tool['name'] === 'get_public_guidance') {
                unset($tool['parameters']['properties']['passages']);
            }
        }
        unset($tool);

        return $all;
    }

    public function execute(string $name, array $args, Request $original, bool $private): array
    {
        abort_unless(isset(self::TOOLS[$name]), 422);
        if ($name === 'get_public_guidance') {
            $purchase = $original->attributes->get('ai_purchase_intent')
                ?? app(PurchaseIntent::class)->resolve((string) $original->input('message', ''), $original->attributes->get('ai_chat_history', []));
            if ($purchase && in_array($args['topic'] ?? '', ['purchase', 'cart', 'extension'], true) && $purchase['intent'] !== 'self') {
                $args = ['topic' => $purchase['topic']];
            }
            abort_if(array_diff(array_keys($args), ['topic', 'passages', 'route']), 422);
            $args = Validator::make($args, ['topic' => 'required|string|max:40', 'route' => 'sometimes|in:'.implode(',', array_keys(ChatRoutes::URLS)), 'passages' => 'sometimes|array|max:8', 'passages.*' => 'integer|min:0|max:100'])->validate();
            if (($args['topic'] ?? null) === 'contacts') {
                $cards = [];
                foreach (config('ai_chat.support_channels', []) as $channel => $url) {
                    $host = parse_url($url, PHP_URL_HOST);
                    if (! in_array($host, ['t.me', 'zalo.me'], true) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
                        continue;
                    }
                    $cards[] = $this->card(ucfirst($channel).' chính thức', ['Liên hệ' => $url], $url, 'external');
                }

                $cards[] = $this->card('Liên hệ nhân viên', ['Hướng dẫn' => 'Chọn kênh liên hệ chính thức để trao đổi trực tiếp. Chatbot chưa chuyển yêu cầu cho nhân viên.'], '/#ho-tro', 'action');
                return ['text' => 'Bạn có thể liên hệ trực tiếp với nhân viên qua các kênh bên dưới. Chatbot chưa chuyển yêu cầu; bạn hãy mở kênh phù hợp để trao đổi.', 'cards' => $cards];
            }
            $docs = json_decode(file_get_contents(resource_path('ai/knowledge.json')), true, 512, JSON_THROW_ON_ERROR);
            $topic = $args['topic'] ?? '';
            $found = array_filter($docs, fn ($d) => ($d['topic'] ?? null) === $topic && app(KnowledgeRetriever::class)->approved($d));
            if (! $found) {
                return $this->action('Hướng dẫn và hỗ trợ', '/huong-dan', 'Chọn nội dung hướng dẫn hoặc liên hệ nhân viên để xác minh thông tin chưa được công bố.');
            }
            if (config('business.writes_enabled') !== true && in_array($topic, ['purchase', 'cart', 'support'], true)) {
                return ['text' => 'Hiện hệ thống đang tạm khóa gửi yêu cầu mới. Bạn vẫn có thể xem hướng dẫn, tra cứu thông tin đã có hoặc liên hệ nhân viên để được tư vấn; chưa thể gửi yêu cầu trực tiếp trên website.', 'cards' => [$this->card('Hướng dẫn và hỗ trợ', ['Hướng dẫn' => 'Liên hệ nhân viên qua các kênh chính thức để xác nhận bước tiếp theo.'], '/#ho-tro')]];
            }
            // Current verified guides include the legacy public summaries. Avoid
            // flooding a simple answer with several overlapping source cards.
            $current = array_filter($found, fn ($d) => str_starts_with($d['document_id'], 'guide-'));
            if ($current) {
                $found = $current;
            }
            if (str_starts_with($topic, 'staff_purchase') || in_array($topic, ['product_selection', 'purchase_quote', 'purchase_consultation'], true)) {
                $text = implode("\n\n", array_column(array_values($found), 'content'));
                if (in_array($topic, ['staff_purchase', 'purchase_quote'], true)) {
                    $text .= "\n\n".app(PurchaseIntent::class)->nextStep((string) $original->input('message', ''), $original->attributes->get('ai_chat_history', []));
                }
                if (config('business.writes_enabled') !== true) $text .= "\n\nHiện hệ thống tạm khóa tạo yêu cầu mới; nhân viên cần xác nhận khả năng tiếp nhận trước khi tạo đơn.";
                return ['text' => $text, 'cards' => $this->execute('get_public_guidance', ['topic' => 'contacts'], $original, $private)['cards'],
                    'sources' => array_map(fn ($d) => ['id' => $d['document_id'], 'title' => $d['title'], 'url' => $d['source']], array_values($found))];
            }
            $cards = array_map(function ($d) use ($args, $topic) {
                // Keep the verified context together: cutting isolated sentences
                // can lose conditions, caveats or the second half of a comparison.
                return $this->card($d['title'], ['Hướng dẫn' => $d['content']], app(ChatRoutes::class)->forTopic($topic, $args['route'] ?? null, $d['source']));
            }, array_values($found));
            foreach ($cards as &$card) {
                $card['collapsed'] = true;
            }
            unset($card);
            $question = Str::lower(Str::ascii((string) $original->input('message', '')));
            $focusedPayment = null;
            if ($topic === 'payments' && preg_match('/\b(dat coc|coc la gi)\b/', $question)) {
                $focusedPayment = 'Đặt cọc là khoản bạn thanh toán trước, được đối trừ vào giá trị đơn; không phải một khoản phí cộng thêm. Tỷ lệ và số tiền cần đặt cọc phải xem theo báo giá, chính sách áp dụng và phiếu của đơn cụ thể. Bạn đã có mã đơn hoặc phiếu đặt cọc chưa?';
            } elseif ($topic === 'payments' && preg_match('/\b(thanh toan roi.*chua|chuyen khoan.*chua)\b/', $question)) {
                $focusedPayment = 'Chưa thể xác nhận hệ thống đã nhận tiền chỉ từ thông báo chuyển khoản. Bạn kiểm tra mã tham chiếu, nội dung chuyển khoản, số tiền và lịch sử giao dịch; giữ chứng từ để nhân viên đối soát. Đừng chuyển lại chỉ vì giao diện chưa cập nhật. Bạn gửi mã phiếu hoặc mã tham chiếu giao dịch để kiểm tra nhé.';
            }
            if ($topic === 'payments' && ! $focusedPayment) {
                $cards = array_merge($cards, $this->execute('get_payment_methods', [], $original, $private)['cards']);
            }

            return ['text' => $focusedPayment ? $focusedPayment."\n\n[Xem phiếu thanh toán](/tai-khoan/thanh-toan-don/)" : implode("\n\n", array_map(fn ($d) => ($d['summary'] ?? $d['content'])."\n\n[Xem hướng dẫn](".app(ChatRoutes::class)->forTopic($topic, $args['route'] ?? null, $d['source']).')', array_values($found))), 'cards' => $cards];
        }
        if ($name === 'get_pricing_policy') {
            abort_if(array_diff(array_keys($args), ['weight_kg', 'actual_length', 'actual_width', 'actual_height']), 422);
            $args = Validator::make($args, ['weight_kg' => 'sometimes|numeric|min:0.001|max:100000', 'actual_length' => 'sometimes|numeric|gt:0|max:10000|required_with:actual_width,actual_height', 'actual_width' => 'sometimes|numeric|gt:0|max:10000|required_with:actual_length,actual_height', 'actual_height' => 'sometimes|numeric|gt:0|max:10000|required_with:actual_length,actual_width'])->validate();
            $r = Request::create('/customer-portal/public-pricing', 'GET');
            $r->setLaravelSession($original->session());
            $r->setUserResolver(fn () => $private ? $original->user('customer') : null);
            $data = app(PublicPricingController::class)->index($r)->getData(true);
            $reply = app(CustomerAdvice::class)->pricing($data, (string) $original->input('message', ''));
            $question = Str::lower(Str::ascii((string) $original->input('message', '')));
            if (preg_match('/\b(can nang|can quy doi|cong kenh|can tinh phi)\b/', $question)) {
                $reply = ['text' => 'Cước vận chuyển dùng mức lớn hơn giữa cân nặng thực tế và cân quy đổi từ kích thước. Vì hàng cồng kềnh chiếm nhiều chỗ, kiện nhẹ vẫn có thể có cân tính phí cao hơn cân thực. Bạn gửi cân nặng và dài × rộng × cao (cm) để hệ thống kiểm tra; số tiền còn phụ thuộc tuyến, phương thức và kho nhận.', 'cards' => [], 'sources' => []];
            }
            if (isset($args['actual_length'], $args['actual_width'], $args['actual_height'])) {
                $volume = CrossBorderWeight::volumetric($args);
                $fields = ['Cân quy đổi (kg)' => app(CustomerAdvice::class)->number($volume)];
                if (isset($args['weight_kg'])) {
                    $fields['Cân tính phí (kg)'] = app(CustomerAdvice::class)->number(BigDecimal::max(CrossBorderWeight::kg($args['weight_kg']), $volume));
                }
                $reply['cards'][] = $this->card('Khối lượng tính cước', $fields, '/bang-gia');
            }

            return $reply;
        }
        if (in_array($name, ['get_shipping_options', 'estimate_shipping_cost'], true)) {
            $allowed = ['service_type', 'weight_kg', 'product_price_cny', 'quantity', 'service_id', 'route_id', 'warehouse_id', 'delivery_method', 'measurement_mode', 'actual_length', 'actual_width', 'actual_height'];
            abort_if(array_diff(array_keys($args), $allowed), 422);
            $publicRequest = Request::create('/customer-portal/public-pricing', 'GET', $args);
            $publicRequest->setLaravelSession($original->session());
            $publicRequest->setUserResolver(fn () => $private ? $original->user('customer') : null);
            if ($name === 'get_shipping_options') {
                $data = app(PublicPricingController::class)->index($publicRequest)->getData(true);
                if (empty($data['options'])) {
                    return $this->action('Cần xác nhận tuyến và chi phí', '/bang-gia', 'Hiện chưa có tuyến công khai phù hợp để tính cước tự động. Vui lòng cung cấp trọng lượng, loại dịch vụ, điểm nhận và liên hệ nhân viên để được xác nhận báo giá.');
                }
                $cards = collect($data['options'])->take(8)->map(function ($o) {
                    $fields = ['Điểm nhận' => $o['destination']];
                    if (isset($o['eta_min_days'], $o['eta_max_days'])) {
                        $fields['Thời gian dự kiến'] = $o['eta_min_days'].' – '.$o['eta_max_days'].' ngày; cần xác nhận theo chuyến, không phải cam kết ngày giao.';
                    }
                    foreach ($o['rate']['details'] ?? [] as $i => $band) {
                        $fields['Mức cước '.($i + 1)] = app(CustomerAdvice::class)->number($band['min'] ?? '0').($band['max'] === null ? ' kg trở lên' : ' – '.app(CustomerAdvice::class)->number($band['max']).' kg').': '.$this->vnd($band['price']).(($band['type'] ?? '') === 'per_kg' ? '/kg' : ' theo mức');
                    }
                    $fields['Lưu ý'] = $o['configuration_error'] ?? 'Cước tham khảo cho khách theo tuyến. Cách áp dụng bậc và tổng cước cần kiểm tra bằng công cụ ước tính.';

                    return $this->card($o['service_name'].' · '.$o['route_name'], $fields, '/bang-gia');
                })->all();
                $cards[] = $this->card('Thông tin cần để tính cước', ['Hướng dẫn' => 'Vui lòng cho biết trọng lượng, mua hộ hay ký gửi, tuyến và nhận tại kho hay giao tận nơi. Báo giá cuối cùng cần căn cứ cân đo và phí thực tế.'], '/bang-gia');

                return ['text' => 'Bạn có thể so sánh vận chuyển nhanh và thường theo mức cước, tuyến nhận và thời gian dự kiến trong từng phương án dưới đây. Thời gian thực tế cần xác nhận theo chuyến; chưa thể chốt tổng cước khi thiếu cân nặng hoặc kích thước.', 'cards' => $cards, 'public_options' => array_map(fn ($o) => array_intersect_key($o, array_flip(['service_id', 'route_id', 'warehouse_id', 'service_name', 'route_name'])), $data['options'])];
            }
            if (array_diff(['service_type', 'weight_kg', 'delivery_method'], array_keys($args))) {
                return $this->action('Cần thông tin tính giá', '/bang-gia', 'Vui lòng cung cấp loại dịch vụ (mua hộ/ký gửi), trọng lượng, tuyến và hình thức nhận hàng.');
            }
            $data = app(PublicPricingController::class)->estimate($publicRequest)->getData(true);
            $fields = [];
            foreach ($data['lines'] ?? [] as $line) {
                $fields[$line['label'] ?? $line['code']] = isset($line['amount_vnd']) ? $this->vnd($line['amount_vnd']) : 'Cần xác nhận';
            }
            if (isset($data['known_total_vnd'])) {
                $fields['Tạm tính các khoản đã biết'] = $this->vnd($data['known_total_vnd']);
            }
            $fields['Lưu ý'] = $data['notice'] ?? 'Đây là ước tính; giá cuối cùng được xác nhận theo đơn.';
            $fields['Cân tính phí (kg)'] = $data['chargeable_weight'] ?? 'Cần xác minh';
            $fields['Khoản chưa xác định'] = implode('; ', $data['missing'] ?? []);

            return ['cards' => [$this->card('Ước tính chi phí', $fields, '/bang-gia')]];
        }
        abort_if(array_diff(array_keys($args), ['code', 'id', 'group', 'reference', 'unpaid', 'not_in_vietnam']), 422);
        $args = Validator::make($args, ['code' => 'sometimes|string|max:150', 'id' => 'sometimes|integer|min:1', 'group' => 'sometimes|in:processing,shipping,complete,issue,payment', 'reference' => 'sometimes|in:last,latest', 'unpaid' => 'sometimes|boolean', 'not_in_vietnam' => 'sometimes|boolean'])->validate();
        if (! $private && $name === 'get_payment_methods') {
            return $this->action('Xem phương thức thanh toán', '/dang-nhap?redirect=%2Ftai-khoan%2Fthanh-toan-don%2F', 'Phương thức thực tế phụ thuộc tài khoản và từng phiếu. Đăng nhập để kiểm tra ví, QR SePay và điều kiện COD hoặc trả sau; không mặc định mọi tài khoản đều được sử dụng.', 'login');
        }
        if (! $private) {
            return $this->action('Đăng nhập để tra cứu', '/dang-nhap?redirect=%2Ftai-khoan%2F', 'Vui lòng đăng nhập để tra cứu dữ liệu thuộc tài khoản của bạn.', 'login');
        }
        $account = $original->user('customer');
        abort_unless($account, 401);
        $customerId = (int) $account->customer_id;
        $request = Request::create('/customer-portal/chat/tools', 'GET');
        $request->setUserResolver(fn () => $account);
        $request->setLaravelSession($original->session());
        $kind = $name === 'get_payment_status' ? 'transaction' : (str_contains($name, 'payment') || $name === 'get_collection_eligibility' ? 'voucher' : (str_contains($name, 'support_case') ? 'case' : (in_array($name, ['track_shipment', 'get_shipping_timeline', 'get_package_detail']) ? 'package' : 'order')));
        $code = app(ChatContext::class)->code($args, $original, $kind);
        $id = $args['id'] ?? null;
        if ($name === 'prepare_support_request') {
            $message = trim((string) $original->input('message', 'Tôi cần hỗ trợ về đơn hàng.'));
            if (str_contains(Str::ascii(mb_strtolower($message)), 'bo sung bang chung')) {
                return $this->action('Bổ sung bằng chứng vào hồ sơ hiện có', '/tai-khoan/ho-tro/', 'Chọn yêu cầu hỗ trợ đã gửi, mở hồ sơ và dùng phần đính kèm để bổ sung bằng chứng. Không cần tạo một yêu cầu mới cho cùng sự việc.');
            }
            abort_unless(app(ChatTurnPolicy::class)->classify($message) === 'draft', 422);
            $draft = app(ChatContext::class)->draft($original);
            if ($code === '') {
                $code = app(ChatContext::class)->code(['reference' => 'last'], $original, 'order');
            }
            if ($code !== '') {
                $draft['order'] = (string) Order::where('customer_id', $customerId)->where('order_code', $code)->firstOrFail()->id;
            }
            $token = (string) Str::uuid();
            DB::connection('ai_chat')->table('ai_handoffs')->insert(['conversation_id' => app(ChatHistoryStore::class)->conversation($original)->id, 'destination' => 'support-center', 'token' => $token, 'encrypted_payload' => Crypt::encryptString(json_encode($draft, JSON_UNESCAPED_UNICODE)), 'created_at' => now()]);

            return $this->action('Kiểm tra nội dung yêu cầu', '/tai-khoan/ho-tro/?create=1&chat_handoff='.$token, 'Nội dung trao đổi đã được chuẩn bị trong form hỗ trợ. Bạn chọn đơn, bổ sung bằng chứng, kiểm tra và xác nhận trước khi gửi. Chưa có yêu cầu nào được tạo.');
        }
        if ($name === 'get_my_orders') {
            $groups = ['processing' => ['pending', 'deposited', 'purchasing'], 'shipping' => ['awaiting_tracking', 'waiting_cn_warehouse', 'receiving', 'shipped'], 'complete' => ['delivered', 'completed'], 'issue' => ['complaint', 'cancelled'], 'payment' => ['awaiting_deposit']];
            $rows = Order::where('customer_id', $customerId)->when(isset($args['group']), fn ($q) => $q->whereIn('status', $groups[$args['group']]))->latest('id')->limit(($args['reference'] ?? null) === 'latest' ? 1 : 5)->get();
            foreach ($rows as $row) {
                $this->remember($original, 'order', $row->order_code, $row->id);
            }

            return ['cards' => $rows->map(function ($row) {
                $packages = app(CustomerLogisticsService::class)->orderTrackingResults($row)->flatMap(fn ($group) => $group['packages'])->unique('id');

                return $this->card('Đơn '.$row->order_code, ['Trạng thái' => $row->status, 'Số kiện đã ghi nhận' => $packages->count(), 'Vị trí các kiện' => $packages->map(fn ($p) => ($p['tracking_number'] ?? 'Kiện').' · '.($p['warehouse']['label'] ?? 'Chưa xác nhận'))->implode('; ') ?: 'Chưa có vị trí kiện được xác nhận', 'Cập nhật' => $row->updated_at?->toIso8601String()], '/tai-khoan/don-mua-ho/chi-tiet/?id='.$row->id);
            })->all()];
        }
        if (in_array($name, ['get_order_detail', 'get_order_financials', 'get_order_history', 'get_order_shipments', 'get_cancellation_eligibility'])) {
            if ($code === '') {
                return $this->action('Cần mã đơn hàng', '/tai-khoan/don-mua-ho/', 'Bạn muốn tra cứu mã đơn nào?');
            }
            $order = Order::where('customer_id', $customerId)->where('order_code', $code)->firstOrFail();
            $this->remember($original, 'order', $order->order_code, $order->id);
            if ($name === 'get_order_financials') {
                $vouchers = PaymentVoucher::where('customer_id', $customerId)->where('order_id', $order->id)->whereIn('status', ['waiting_payment', 'partial_paid', 'paid'])->get();
                $fields = ['Mã đơn' => $order->order_code, 'Giới hạn' => 'Chỉ là chứng từ đã ghi nhận; không tự suy tổng chi phí cuối cùng khi còn phí/chứng từ chưa xác nhận.'];
                if ($vouchers->isEmpty()) {
                    $fields['Kết quả'] = 'Chưa có phiếu thanh toán đã xác nhận cho đơn này. Không đủ dữ liệu để báo tổng tiền chính xác.';
                } else {
                    $fields['Tổng đã lập phiếu'] = $this->vnd($vouchers->sum('total_amount'));
                    $fields['Đã thanh toán'] = $this->vnd($vouchers->sum('paid_amount'));
                    $fields['Còn phải thanh toán'] = $this->vnd($vouchers->sum(fn ($v) => app(CustomerFinanceService::class)->voucherRemaining($v)));
                    $fields['Phiếu liên quan'] = $vouchers->pluck('voucher_code')->implode(', ');
                    foreach ($vouchers as $v) {
                        $this->remember($original, 'voucher', $v->voucher_code, $v->id);
                    }
                }

                return ['cards' => [$this->card('Thanh toán đơn '.$order->order_code, $fields, '/tai-khoan/thanh-toan-don/')]];
            }
            if ($name === 'get_order_detail') {
                $shipments = app(CustomerLogisticsService::class)->orderTrackingResults($order);
                $packages = $shipments->flatMap(fn ($group) => $group['packages'])->unique('id');

                return ['cards' => [$this->card('Đơn '.$order->order_code, ['Trạng thái' => $order->status, 'Mua hàng tại shop' => $order->taobaoPurchaseOrders()->where('status', 'confirmed')->exists() ? 'Đã có xác nhận mua hàng' : 'Chưa có xác nhận mua hàng', 'Số kiện đã ghi nhận' => $packages->count(), 'Kiện đến Việt Nam' => $packages->filter(fn ($p) => in_array($p['status']['key'] ?? '', ['vn_received', 'arrived_vn', 'delivered'], true))->count(), 'Cập nhật' => $order->updated_at?->toIso8601String()], '/tai-khoan/don-mua-ho/chi-tiet/?id='.$order->id)]];
            }
            $response = match ($name) {
                'get_order_history' => app(CustomerPurchaseController::class)->orderHistory($request, $order->id),
                'get_order_shipments' => app(CustomerLogisticsController::class)->orderShipments($request, $order->id, app(GhnTaskStagingLabel::class)),
                default => app(SupportCaseController::class)->eligibility($request, $order->id, app(CancellationEligibility::class)),
            };
            $data = $response->getData(true);
            $events = array_slice($data['journey']['events'] ?? [], -8);
            $fields = ['Trạng thái' => $order->status];
            foreach ($events as $i => $event) {
                $fields['Mốc '.($i + 1)] = ($event['title'] ?? '').' · '.($event['occurred_at'] ?? 'Chưa có thời gian xác nhận');
            }
            if ($name === 'get_order_shipments') {
                return ['cards' => $this->shipmentCards($data, $original)];
            }
            if ($name === 'get_cancellation_eligibility') {
                $fields += ['Có thể gửi yêu cầu' => ($data['can_request'] ?? false) ? 'Có' : 'Chưa đủ điều kiện', 'Kiểm tra hủy' => $data['reason'] ?? 'Cần xác minh.'];
            }

            return ['cards' => [$this->card('Đơn '.$order->order_code, $fields, '/tai-khoan/don-mua-ho/chi-tiet/?id='.$order->id)], 'detail' => $data];
        }
        if (in_array($name, ['track_shipment', 'get_shipping_timeline', 'get_package_detail'])) {
            if (! $id && $code === '') {
                return $this->action('Cần thông tin kiện hàng', '/tai-khoan/tra-cuu/', 'Vui lòng cung cấp mã vận đơn hoặc mã đơn hàng.');
            }
            $request->query->set('code', $code);
            $response = $name === 'get_package_detail' && $id ? app(CustomerLogisticsController::class)->show($request, $id) : app(CustomerLogisticsController::class)->tracking($request);
            $data = $response->getData(true);

            return ['cards' => $this->shipmentCards($data, $original)];
        }
        if ($name === 'get_my_packages') {
            if ($code !== '') {
                $order = Order::where('customer_id', $customerId)->where('order_code', $code)->firstOrFail();
                $this->remember($original, 'order', $order->order_code, $order->id);
                $data = app(CustomerLogisticsController::class)->orderShipments($request, $order->id, app(GhnTaskStagingLabel::class))->getData(true);

                return ['cards' => $this->shipmentCards($data, $original, (bool) ($args['not_in_vietnam'] ?? false))];
            }
            $request->query->set('per_page', 50);
            $data = app(CustomerLogisticsController::class)->index($request)->getData(true);
            $cards = $this->shipmentCards(['results' => [['packages' => $data['packages'] ?? []]]], $original, (bool) ($args['not_in_vietnam'] ?? false));
            if (($data['pagination']['last_page'] ?? 1) > 1) {
                $cards[] = $this->card('Danh sách còn trang khác', ['Lưu ý' => 'Kết quả chỉ từ trang đầu, tối đa 50 kiện; chưa thể kết luận tổng theo bộ lọc. Mở danh sách hoặc nhập mã đơn để giới hạn phạm vi.'], '/tai-khoan/tra-cuu/');
            }

            return ['cards' => $cards];
        }
        if (in_array($name, ['get_wallet_balance', 'get_outstanding_balance'])) {
            $data = app(CustomerFinanceController::class)->summary($request)->getData(true);

            return ['cards' => [$this->card('Ví và công nợ', ['Số dư ví' => $this->vnd($data['balance_vnd']), 'Cần thanh toán' => $this->vnd($data['outstanding_vnd'])], '/tai-khoan/vi/')]];
        }
        if ($name === 'get_payment_methods') {
            $data = app(CustomerFinanceController::class)->summary($request)->getData(true);
            $writes = config('business.financial_writes_enabled') === true;

            return ['cards' => [$this->card('Phương thức thanh toán', ['Ví tài khoản' => $writes ? 'Kiểm tra số dư và lựa chọn trên phiếu trước khi thanh toán.' : 'Đang tạm khóa thao tác thanh toán; vẫn có thể tra cứu số dư.', 'QR SePay' => $writes && ($data['sepay_available'] ?? false) ? 'Có kênh SePay đã xác minh; tạo QR theo đúng phiếu.' : 'Chưa khả dụng để tạo thanh toán tự động.', 'COD và trả sau' => 'Hai phương án khác nhau; phải kiểm tra từng phiếu và trạng thái phê duyệt.', 'Thực hiện thanh toán' => 'Thao tác trên trang thanh toán của hệ thống; chatbot không ghi nhận hoặc thực hiện chuyển tiền.'], '/tai-khoan/thanh-toan-don/')]];
        }
        if (in_array($name, ['get_payment_vouchers', 'get_payment_detail', 'get_collection_eligibility'])) {
            $query = PaymentVoucher::where('customer_id', $customerId);
            if ($name !== 'get_payment_vouchers' && ! $id && $code === '') {
                $choices = $this->execute('get_payment_vouchers', [], $original, true);
                $choices['cards'][] = $this->card('Chọn mã phiếu để kiểm tra', ['Hướng dẫn' => 'Cho biết mã phiếu trong danh sách để xem từng khoản phí và quyền giao nhận. Không cần ID nội bộ.'], '/tai-khoan/thanh-toan-don/');
                if ($name === 'get_collection_eligibility') {
                    $choices['cards'] = array_merge($this->execute('get_payment_methods', [], $original, true)['cards'], $choices['cards']);
                }

                return $choices;
            }
            if ($name === 'get_payment_vouchers') {
                if ($args['unpaid'] ?? false) {
                    $query->whereIn('status', ['waiting_payment', 'partial_paid'])->whereColumn('total_amount', '>', 'paid_amount');
                }
                $rows = $query->latest('id')->limit(($args['reference'] ?? null) === 'latest' ? 1 : 5)->get();
            } else {
                $rows = collect([$query->when($id, fn ($q) => $q->whereKey($id))->when($code !== '', fn ($q) => $q->where('voucher_code', $code))->firstOrFail()]);
            }
            foreach ($rows as $row) {
                $this->remember($original, 'voucher', $row->voucher_code, $row->id);
            }
            $cards = $rows->map(fn ($row) => $this->card('Phiếu '.$row->voucher_code, ['Trạng thái' => $row->status, 'Tổng tiền' => $this->vnd($row->total_amount), 'Đã trả' => $this->vnd($row->paid_amount), 'Còn lại' => $this->vnd(app(CustomerFinanceService::class)->voucherRemaining($row))], '/tai-khoan/thanh-toan-don/'))->all();
            if ($name === 'get_payment_detail') {
                $labels = ['order_amount' => 'Tiền hàng', ChinaPurchaseShipping::ITEM_TYPE => 'Vận chuyển nội địa Trung Quốc', 'weight_fee' => 'Cước Trung Quốc – Việt Nam', 'domestic_shipping' => 'Giao hàng nội địa Việt Nam', 'surcharge' => 'Phụ phí', 'purchase_fee' => 'Phí mua hộ', 'deposit_applied' => 'Tiền cọc đã áp dụng', 'customer_credit' => 'Tiền dư đã áp dụng'];
                $fields = [];
                foreach ($rows->first()->items()->whereIn('item_type', array_keys($labels))->limit(12)->get() as $index => $item) {
                    $fields[($index + 1).'. '.$labels[$item->item_type]] = $this->vnd($item->amount);
                }
                if (! $fields) {
                    $fields['Lưu ý'] = 'Phiếu chưa có các dòng chi tiết phí được xác nhận. Vui lòng đối soát hoặc xem chứng từ đầy đủ; chatbot không tự phân bổ số tiền.';
                }
                $cards[] = $this->card('Chi tiết các khoản trên phiếu', $fields, '/tai-khoan/thanh-toan-don/');
            }
            if ($name === 'get_collection_eligibility') {
                $data = app(CustomerPaymentCollectionController::class)->show($request, $rows->first()->id)->getData(true);
                $labels = ['cod' => 'Thanh toán khi nhận hàng', 'postpaid' => 'Trả sau', 'pickup_pay' => 'Thanh toán tại kho'];
                $cards[] = $this->card('Điều kiện thanh toán và giao nhận', ['Phương thức có thể yêu cầu' => implode(', ', array_map(fn ($m) => $labels[$m] ?? $m, $data['available_methods'] ?? [])) ?: 'Không có lựa chọn mới khả dụng', 'Trạng thái phê duyệt' => $data['authorization']['status'] ?? 'Chưa có xác nhận', 'Lưu ý' => $data['cod_block_reason'] ?: 'Khả dụng không đồng nghĩa đã phê duyệt. Xem phiếu để kiểm tra đầy đủ.'], '/tai-khoan/thanh-toan-don/');
            }

            return ['cards' => $cards];
        }
        if ($name === 'get_payment_status') {
            if ($code === '') {
                return $this->action('Cần mã giao dịch', '/tai-khoan/vi/', 'Vui lòng cung cấp mã tham chiếu giao dịch.');
            }
            $row = CustomerPaymentIntent::where('customer_id', $customerId)->where('reference', $code)->firstOrFail();
            $this->remember($original, 'transaction', $row->reference, $row->id);

            return ['cards' => [$this->card('Giao dịch '.$row->reference, ['Trạng thái' => $row->status, 'Số tiền' => $this->vnd($row->amount_vnd)], '/tai-khoan/vi/')]];
        }
        if ($name === 'get_my_support_cases') {
            $data = app(SupportCaseController::class)->index($request)->getData(true);
            foreach ($data['data'] ?? [] as $row) {
                $this->remember($original, 'case', $row['code'], $row['id']);
            }
            $cards = collect($data['data'] ?? [])->take(5)->map(fn ($row) => $this->card('Yêu cầu '.$row['code'], ['Trạng thái' => $row['customer_progress']['label'] ?? $row['status']], '/tai-khoan/ho-tro/?case='.$row['id']))->all();

            return ['cards' => $cards];
        }
        if ($name === 'get_support_case_detail') {
            if (! $id && $code === '') {
                return $this->execute('get_my_support_cases', [], $original, true);
            }
            $q = SupportCase::where('customer_id', $customerId);
            $case = $q->when($id, fn ($q) => $q->whereKey($id))->when($code !== '', fn ($q) => $q->where('code', $code))->firstOrFail();
            $this->remember($original, 'case', $case->code, $case->id);
            $data = app(SupportCaseController::class)->show($request, $case->id, app(CancellationEligibility::class))->getData(true);
            $fields = ['Trạng thái' => $data['case']['customer_progress']['label'] ?? $data['case']['status'] ?? 'Đang xác minh', 'Hoàn tiền' => 'Phê duyệt phương án không đồng nghĩa đã thực hiện hoàn/ghi ví. Xem phần hoàn tiền và lịch sử giao dịch.'];
            foreach ($data['case']['refunds'] ?? [] as $i => $refund) {
                $fields['Khoản hoàn '.($i + 1)] = $refund['status'] ?? 'Cần kiểm tra';
            }

            return ['cards' => [$this->card('Yêu cầu '.$case->code, $fields, '/tai-khoan/ho-tro/?case='.$case->id)]];
        }
        app(SupportCaseController::class)->requestOptions($request);

        return $this->action('Lựa chọn hỗ trợ', '/tai-khoan/ho-tro/?create=1', 'Đã kiểm tra các lựa chọn hỗ trợ hiện có. Chọn đơn hàng trong form để xem yêu cầu được phép theo trạng thái thực tế.');
    }

    private function remember(Request $request, string $kind, string $code, int $id): void
    {
        $refs = $request->attributes->get('ai_chat_resolved_refs', []);
        $refs[] = compact('kind', 'code', 'id');
        $request->attributes->set('ai_chat_resolved_refs', $refs);
    }

    private function shipmentCards(array $data, ?Request $request = null, bool $notInVietnam = false): array
    {
        $cards = [];
        $packages = isset($data['package']) ? [$data['package']] : [];
        foreach ($data['results'] ?? [] as $group) {
            foreach ($group['packages'] ?? [] as $package) {
                $packages[] = $package;
            }
            if (empty($group['packages'])) {
                $cards[] = $this->card('Vận đơn '.($group['tracking']['number'] ?? ''), ['Trạng thái' => $group['tracking']['status'] ?? 'Đã ghi nhận', 'Đơn hàng' => $group['order']['code'] ?? 'Chưa có mã'], '/tai-khoan/tra-cuu/');
            }
        }
        $packages = array_values(collect($packages)->unique('id')->all());
        $scopeCount = count($packages);
        if ($notInVietnam) {
            $packages = array_values(array_filter($packages, fn ($p) => ! in_array($p['status']['key'] ?? '', ['vn_received', 'arrived_vn', 'delivered'], true)));
        }
        if ($scopeCount || $notInVietnam) {
            $cards[] = $this->card('Kết quả kiện trong phạm vi tra cứu', ['Số kiện đã tra được' => $scopeCount] + ($notInVietnam ? ['Số kiện chưa về Việt Nam' => count($packages)] : []), '/tai-khoan/tra-cuu/');
        }
        foreach (array_slice($packages, 0, 8) as $p) {
            if ($request && ! empty($p['tracking_number'])) {
                $this->remember($request, 'package', $p['tracking_number'], (int) $p['id']);
            }
            $fields = ['Trạng thái' => $p['status']['label'] ?? 'Chưa xác nhận', 'Vị trí hiện tại' => $p['warehouse']['label'] ?? 'Chưa xác nhận', 'Vận đơn' => $p['tracking_number'] ?? 'Chưa có mã', 'Cập nhật' => $p['latest_event_at'] ?? 'Chưa có thời gian xác nhận'];
            foreach (array_slice($p['timeline'] ?? [], -5) as $i => $event) {
                $fields['Mốc '.($i + 1)] = ($event['label'] ?? '').' · '.($event['occurred_at'] ?? 'Chưa xác nhận');
            }
            $cards[] = $this->card($p['display_code'] ?? 'Kiện hàng', $fields, '/tai-khoan/tra-cuu/');
        }
        if (count($packages) > 8) {
            $cards[] = $this->card('Còn kết quả khác', ['Hướng dẫn' => 'Đang hiển thị 8 trong '.count($packages).' kiện đã tra được. Mở danh sách hoặc cung cấp mã kiện để xem cụ thể.'], '/tai-khoan/tra-cuu/');
        }

        return $cards;
    }

    private function card(string $title, array $fields, string $url, string $type = 'data'): array
    {
        return compact('title', 'fields', 'url', 'type');
    }

    private function action(string $title, string $url, string $text, string $type = 'action'): array
    {
        return ['cards' => [$this->card($title, ['Hướng dẫn' => $text], $url, $type)]];
    }

    private function vnd(mixed $value): string
    {
        return app(CustomerAdvice::class)->number(BigDecimal::of((string) $value)->toScale(0, RoundingMode::HALF_UP)).' ₫';
    }
}
