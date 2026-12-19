<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FeeRateCard;
use App\Models\Order;
use App\Services\Auth\PermissionService;
use App\Services\Fees\PurchaseFeeCalculator;
use App\Services\Fees\PurchaseFeeService;
use App\Services\Orders\OrderPricingService;
use App\Services\Reports\FinancialReportScope;
use App\Support\BusinessWriteGuard;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PurchaseFeeController extends Controller
{
    public function __construct(private PermissionService $permissions, private PurchaseFeeService $fees, private PurchaseFeeCalculator $calculator) {}

    public function index(Request $r): array
    {
        $this->permissions->authorize($r->user(), 'purchase_fees.read');

        return ['enabled' => (bool) config('purchase_fees.enabled'), 'installed' => $this->fees->installed(),
            'can_edit' => $this->permissions->allows($r->user(), 'purchase_fees.update'),
            'can_publish' => $this->permissions->allows($r->user(), 'purchase_fees.publish'),
            'cards' => $this->fees->installed() ? FeeRateCard::with('details')->where('service_id', DB::table('fee_services')->where('code', 'PURCHASE')->value('id'))->orderByDesc('version')->get() : [],
            'audit' => $this->fees->installed() ? AuditLog::where('entity_type', 'FeeRateCard')->orderByDesc('id')->limit(100)->get() : []];
    }

    public function save(Request $r): FeeRateCard
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->permissions->authorize($r->user(), 'purchase_fees.update');
        $data = $r->validate(['id' => 'nullable|integer', 'name' => 'required|string|max:255', 'effective_from' => 'required|date',
            'effective_to' => 'nullable|date|after:effective_from', 'details' => 'required|array|min:1|max:100',
            'details.*.amount_from_vnd' => 'required|integer|min:0', 'details.*.amount_to_vnd' => 'nullable|integer|min:0', 'details.*.percentage' => 'required|numeric|min:0|max:100']);
        $bands = $this->calculator->validate($data['details']);

        return DB::transaction(function () use ($data, $bands, $r) {
            $service = DB::table('fee_services')->where('code', 'PURCHASE')->lockForUpdate()->first();
            abort_unless($service, 503, 'Chưa cài đặt danh mục phí mua hộ.');
            $card = ! empty($data['id']) ? FeeRateCard::lockForUpdate()->findOrFail($data['id']) : new FeeRateCard;
            abort_if($card->exists && $card->status !== 'draft', 409, 'Bảng giá đã công bố không thể sửa; hãy tạo phiên bản mới.');
            abort_if($card->exists && (int) $card->service_id !== (int) $service->id, 422, 'Sai dịch vụ.');
            $card->calculation_method = 'progressive_tier';
            $before = $card->exists ? $card->load('details')->toArray() : null;
            $card->fill(['name' => $data['name'], 'effective_from' => Carbon::parse($data['effective_from']), 'effective_to' => empty($data['effective_to']) ? null : Carbon::parse($data['effective_to'])]);
            if (! $card->exists) {
                $card->fill(['service_id' => $service->id, 'version' => (int) FeeRateCard::where('service_id', $service->id)->max('version') + 1, 'created_by' => $r->user()->id, 'status' => 'draft']);
            }
            $card->save();
            $card->details()->delete();
            foreach ($bands as $i => $band) {
                $card->details()->create(['amount_from_vnd' => $band['amount_from_vnd'], 'amount_to_vnd' => $band['amount_to_vnd'] ?? null, 'percentage' => $band['percentage'], 'sort_order' => $i]);
            }
            $this->audit($r, $card->load('details'), 'purchase_rate_draft_saved', $before);

            return $card;
        });
    }

    public function transition(Request $r, int $card): FeeRateCard
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->permissions->authorize($r->user(), 'purchase_fees.publish');
        $action = $r->validate(['action' => 'required|in:publish,retire'])['action'];

        return DB::transaction(function () use ($r, $card, $action) {
            $service = DB::table('fee_services')->where('code', 'PURCHASE')->lockForUpdate()->first();
            $rate = FeeRateCard::with('details')->lockForUpdate()->findOrFail($card);
            abort_unless($service && (int) $rate->service_id === (int) $service->id, 422, 'Sai dịch vụ.');
            $before = $rate->toArray();
            if ($action === 'publish') {
                abort_unless($rate->status === 'draft', 409, 'Chỉ có thể công bố bản nháp.');
                $this->calculator->validate($rate->details->toArray());
                abort_if($rate->effective_to && $rate->effective_to->lte(now()), 422, 'Bảng giá đã hết hạn.');
                $overlap = FeeRateCard::where('service_id', $rate->service_id)->where('status', 'published')->whereKeyNot($rate->id)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $rate->effective_from))
                    ->when($rate->effective_to, fn ($q) => $q->where('effective_from', '<', $rate->effective_to))->exists();
                abort_if($overlap, 409, 'Bảng giá chồng thời gian với phiên bản đã công bố. Ngừng phiên bản cũ trước.');
                $rate->update(['status' => 'published', 'approved_by' => $r->user()->id, 'approved_at' => now()]);
            } else {
                abort_unless($rate->status === 'published', 409, 'Chỉ ngừng bảng giá đã công bố.');
                $rate->update(['status' => 'retired']);
            }
            $this->audit($r, $rate, 'purchase_rate_'.$action, $before);

            return $rate;
        });
    }

    public function preview(Request $r): array
    {
        $this->permissions->authorize($r->user(), 'purchase_fees.read');
        $data = $r->validate(['base_amount_vnd' => 'required|integer|min:0|max:9999999999999', 'card_id' => 'required|integer']);
        $card = FeeRateCard::with('details')->findOrFail($data['card_id']);

        return $this->calculator->calculate((int) $data['base_amount_vnd'], $card->details->toArray(), $card->calculation_method) + ['rate_card_id' => $card->id, 'version' => $card->version];
    }

    public function order(Request $r, int $order): array
    {
        $this->permissions->authorize($r->user(), 'orders.read');

        return $this->fees->forOrder(Order::findOrFail($order),true);
    }

    public function report(Request $r): array
    {
        $this->permissions->authorize($r->user(), 'revenue_report.read');
        $data = $r->validate(['dateFrom' => 'required|date', 'dateTo' => 'required|date|after_or_equal:dateFrom', 'customerId' => 'nullable|integer']);
        $scope = new FinancialReportScope($data);
        if (! $this->fees->installed()) {
            return ['installed' => false, 'totals' => null, 'timeline' => [], 'details' => []];
        }
        // Accrual cohort is the confirmation date, explicitly independent of receipt dates.
        $q = DB::table('order_service_charges as f')->join('orders as o', 'o.id', '=', 'f.order_id')->join('customers as c', 'c.id', '=', 'o.customer_id')
            ->where('f.confirmed_at', '>=', $scope->from)->where('f.confirmed_at', '<', $scope->until)
            ->when($data['customerId'] ?? null, fn ($q, $id) => $q->where('o.customer_id', $id));
        $financial=app(\App\Services\Reports\PurchaseFeeFinancialReporting::class);$projection=$financial->enrich($q);
        $totals = (clone $q)->selectRaw("COALESCE(SUM(CASE WHEN f.status IN ('confirmed','billed') THEN f.final_amount_vnd ELSE 0 END),0) incurred,
            COALESCE(SUM(CASE WHEN f.status='billed' AND f.active_voucher_id IS NOT NULL THEN f.final_amount_vnd ELSE 0 END),0) billed,
            COUNT(DISTINCT CASE WHEN f.status IN ('confirmed','billed') THEN f.order_id END) orders,
            COALESCE(SUM(f.discount_amount_vnd),0) discounts,
            COALESCE(SUM(CASE WHEN f.status='cancelled' THEN f.final_amount_vnd ELSE 0 END),0) cancelled,
            COALESCE(SUM(CASE WHEN f.status='waived' THEN f.gross_amount_vnd ELSE 0 END),0) waived")->first();
        $totals=(object)[...(array)$totals,...$financial->totals((clone $q)->whereIn('f.status',['confirmed','billed','waived']),$projection)];
        $timeline = (clone $q)->whereIn('f.status', ['confirmed', 'billed'])->selectRaw("DATE_FORMAT(CONVERT_TZ(f.confirmed_at,'+00:00','+07:00'),'%Y-%m-%d') period, SUM(".$projection['net'].") amount")->groupBy('period')->orderBy('period')->get();
        $details = (clone $q)->select('f.id', 'o.order_code', 'o.customer_id', 'c.name as customer', 'f.status', 'f.base_amount_vnd', 'f.percentage', 'f.gross_amount_vnd', 'f.discount_amount_vnd', 'f.final_amount_vnd', 'f.confirmed_at', 'f.active_voucher_id');
        foreach($projection as $key=>$sql)$details->selectRaw($sql.' '.$key.'_vnd');
        $details=$details->orderByDesc('f.id')->paginate(50);

        return ['installed' => true, 'totals' => $totals, 'timeline' => $timeline, 'details' => $details, 'cash_collected' => null, 'net_profit' => null,
            'notice' => 'Tập phí theo ngày xác nhận (UTC+7), lọc theo khách. Phí khóa và số đã lập phiếu giữ giá trị gốc; nghĩa vụ ròng trừ chứng từ giảm/đảo đã ghi sổ. Doanh số phí ròng quản trị = phí ròng đã lập phiếu; không phải lợi nhuận hay tiền thực nhận. Công mua đã thực hiện thể hiện giá trị theo lượng mua có chứng cứ, trước điều chỉnh trách nhiệm/miễn giảm. Phân bổ tiền là nguồn còn giữ cho phí, có thể gồm tiền thừa chờ hoàn; không cộng tiền cọc thành doanh thu lần nữa. Nguồn lịch sử thiếu phân bổ: chưa đủ dữ liệu. Chưa có giá vốn trực tiếp để tính lợi nhuận.'];
    }

    public function publicQuote(Request $r): array
    {
        $data = $r->validate(['items' => 'required|array|min:1|max:500', 'items.*.price_cny' => 'present|nullable|numeric|min:0|max:99999999.99', 'items.*.quantity' => 'required|integer|min:1|max:100000']);
        $pricing = app(OrderPricingService::class);
        $rate = $pricing->getActiveExchangeRate();
        $base = 0;
        $cny = '0.00';
        foreach ($data['items'] as $item) {
            if ($item['price_cny'] === null || ! $rate) {
                return ['purchase_fee' => $this->fees->quote(null), 'product_total_vnd' => null, 'product_total_cny' => null, 'exchange_rate' => $rate?->rate];
            }
            $subtotal = $pricing->multiplyCnyByQuantity((string) $item['price_cny'], (int) $item['quantity']);
            abort_if(BigDecimal::of($subtotal)->multipliedBy($rate->rate)->isGreaterThan('9000000000000'), 422, 'Tiền hàng vượt giới hạn an toàn.');
            $cny = $pricing->addCny($cny, $subtotal);
            $base += $pricing->convertCnyToVnd($subtotal, (string) $rate->rate);
            abort_if($base > 9000000000000, 422, 'Tổng tiền hàng vượt giới hạn an toàn.');
        }

        return ['purchase_fee' => $this->fees->quote($base), 'product_total_vnd' => $base, 'product_total_cny' => $cny, 'exchange_rate' => $rate->rate];
    }

    private function audit(Request $r, FeeRateCard $card, string $action, ?array $before): void
    {
        AuditLog::create(['user_id' => $r->user()->id, 'action' => $action, 'entity_type' => 'FeeRateCard', 'entity_id' => (string) $card->id, 'before_data' => $before, 'after_data' => $card->toArray(), 'created_at' => now()]);
    }
}
