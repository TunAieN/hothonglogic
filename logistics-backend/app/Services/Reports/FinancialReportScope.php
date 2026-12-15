<?php

namespace App\Services\Reports;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only scope. Voucher dates and receipt dates deliberately use separate cohorts. */
final class FinancialReportScope
{
    public readonly Carbon $from;

    public readonly Carbon $until;

    public readonly string $timezone;

    public function __construct(public readonly array $input)
    {
        $this->timezone = config('app.business_timezone', 'Asia/Bangkok');
        // RevenueReportInput uses Lighthouse's legacy DateTime scalar (no offset).
        // These fields are calendar selections, not instants. Preserve their Y-m-d
        // even after Lighthouse has parsed them as Carbon in the app's UTC zone.
        $start = Carbon::parse(Carbon::parse($input['dateFrom'] ?? now($this->timezone))->format('Y-m-d'), $this->timezone)->startOfDay();
        $end = Carbon::parse(Carbon::parse($input['dateTo'] ?? now($this->timezone))->format('Y-m-d'), $this->timezone)->startOfDay();
        if ($end->lt($start)) {
            [$start, $end] = [$end, $start];
        }
        if ($start->diffInDays($end) > 3660) {
            throw ValidationException::withMessages(['dateTo' => 'Kỳ báo cáo tối đa 10 năm.']);
        }
        $this->from = $start->utc();
        $this->until = $end->addDay()->utc();
    }

    public static function money(mixed $value): int
    {
        return BigDecimal::of($value ?? '0')->toScale(0, RoundingMode::HALF_UP)->toInt();
    }

    public function dates(Builder $query, string $column): Builder
    {
        return $query->where($column, '>=', $this->from)->where($column, '<', $this->until);
    }

    public function vouchers(bool $dated = true, bool $includeInactive = false): Builder
    {
        $q = DB::table('payment_vouchers as v')->leftJoin('customers as c', 'c.id', '=', 'v.customer_id');
        if (! $includeInactive) {
            $q->whereIn('v.status', ['waiting_payment', 'partial_paid', 'paid']);
        }
        if ($dated) {
            $this->dates($q, 'v.created_at');
        }
        foreach (['warehouseId' => 'v.vn_warehouse_id', 'customerId' => 'v.customer_id', 'customerGroup' => 'c.vip_group', 'paymentStatus' => 'v.status'] as $key => $col) {
            if (isset($this->input[$key]) && $this->input[$key] !== '') {
                if ($key === 'warehouseId' && (string) $this->input[$key] === '0') {
                    $q->whereNull($col);
                } else {
                    $q->where($col, $this->input[$key]);
                }
            }
        }
        $dimension = $this->packages()->whereColumn('p.payment_voucher_id', 'v.id');
        if (! empty($this->input['orderKind'])) {
            $q->whereExists(fn ($order) => $order->selectRaw('1')->from('orders as kind_order')->where('kind_order.service_order_kind', $this->input['orderKind'])
                ->where(fn ($source) => $source->whereColumn('kind_order.id', 'v.order_id')->orWhereExists(fn ($p) => $p->selectRaw('1')->from('payment_voucher_packages as kind_package')
                    ->whereColumn('kind_package.payment_voucher_id', 'v.id')->whereColumn('kind_package.order_id', 'kind_order.id'))));
        }
        if (! empty($this->input['vasServiceCode'])) {
            $q->whereExists(fn ($line) => $line->selectRaw('1')->from('payment_voucher_items as vas_line')->whereColumn('vas_line.payment_voucher_id', 'v.id')
                ->where('vas_line.item_type', 'vas_fee')->where('vas_line.metadata->service_code', $this->input['vasServiceCode']));
        }
        $hasDimension = collect(['serviceCode', 'routeId', 'cnWarehouseId', 'partnerId', 'costStatus'])->contains(fn ($key) => ! empty($this->input[$key]));
        if ($hasDimension) {
            $q->whereExists((clone $dimension)->selectRaw('1'));
        }
        if (! ($this->input['includeDemo'] ?? false)) {
            $q->whereNotExists($this->packages(false)->whereColumn('p.payment_voucher_id', 'v.id')->whereRaw(self::demoSql())->selectRaw('1'));
            $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('payment_transactions as qa')->whereColumn('qa.payment_voucher_id', 'v.id')->whereRaw(self::qaSql('qa')));
        }
        if (! empty($this->input['paymentMethod'])) {
            $q->whereExists(fn ($t) => $t->selectRaw('1')->from('payment_transactions as t')
                ->whereColumn('t.payment_voucher_id', 'v.id')->where('t.status', 'confirmed')->where('t.payment_method', $this->input['paymentMethod']));
        }

        return $q;
    }

    public static function demoSql(): string
    {
        return '(COALESCE(s.is_demo,0)=1 OR COALESCE(ps.is_demo,0)=1 OR COALESCE(r.is_demo,0)=1 OR COALESCE(lp.is_demo,0)=1 OR COALESCE(rc.is_demo,0)=1 OR COALESCE(rs.is_demo,0)=1 OR COALESCE(rr.is_demo,0)=1)';
    }

    public static function qaSql(string $alias): string
    {
        return "(COALESCE($alias.provider,'')='ghn_cod_qa' OR $alias.payment_method='ghn_cod_qa' OR JSON_UNQUOTE(JSON_EXTRACT($alias.verification_details,'$.qa_only'))='true')";
    }

    public function packages(bool $filtered = true): Builder
    {
        $q = DB::table('payment_voucher_packages as p')->leftJoin('vn_packages as vp', 'vp.id', '=', 'p.vn_package_id')
            ->leftJoin('cn_packages as cp', 'cp.id', '=', 'vp.cn_package_id')->leftJoin('cn_batches as b', 'b.id', '=', 'vp.cn_batch_id')
            ->leftJoin('cross_border_services as s', 's.id', '=', 'b.cross_border_service_id')
            ->leftJoin('cross_border_services as ps', 'ps.id', '=', 'cp.cross_border_service_id')
            ->leftJoin('cross_border_routes as r', 'r.id', '=', 'b.cross_border_route_id')
            ->leftJoin('logistics_partners as lp', 'lp.id', '=', 'b.logistics_partner_id')
            ->leftJoin('partner_batch_costs as bc', 'bc.cn_batch_id', '=', 'b.id')
            ->leftJoin('partner_rate_cards as rc', 'rc.id', '=', 'bc.rate_card_id')
            ->leftJoin('shipping_rates as sr', 'sr.id', '=', 'p.shipping_rate_id')
            ->leftJoin('cross_border_services as rs', 'rs.id', '=', 'sr.cross_border_service_id')
            ->leftJoin('cross_border_routes as rr', 'rr.id', '=', 'sr.cross_border_route_id');
        if ($filtered) {
            foreach (['routeId' => 'b.cross_border_route_id', 'cnWarehouseId' => 'cp.warehouse_id', 'partnerId' => 'b.logistics_partner_id', 'costStatus' => 'bc.status'] as $key => $col) {
                if (! empty($this->input[$key])) {
                    $q->where($col, $this->input[$key]);
                }
            }
            if (! empty($this->input['serviceCode'])) {
                if ($this->input['serviceCode'] === 'unclassified') {
                    $q->whereNull('p.service_code_snapshot');
                } else {
                    $q->where('p.service_code_snapshot', $this->input['serviceCode']);
                }
            }
        }

        return $q;
    }

    public function period(string $column): string
    {
        // Persisted timestamps use app UTC; business grouping uses a fixed +07 zone (no DST).
        $date = "CONVERT_TZ($column, '+00:00', '+07:00')";

        return match ($this->input['groupBy'] ?? 'DAY') {
            'WEEK' => "DATE_FORMAT($date, '%x-W%v')",
            'MONTH' => "DATE_FORMAT($date, '%Y-%m')",
            'QUARTER' => "CONCAT(YEAR($date), '-Q', QUARTER($date))",
            'YEAR' => "DATE_FORMAT($date, '%Y')",
            default => "DATE_FORMAT($date, '%Y-%m-%d')",
        };
    }

    public function periodKeys(): array
    {
        $cursor = $this->from->copy()->setTimezone($this->timezone);
        $end = $this->until->copy()->setTimezone($this->timezone);
        $keys = [];
        while ($cursor->lt($end)) {
            $key = match ($this->input['groupBy'] ?? 'DAY') {
                'WEEK' => $cursor->isoFormat('GGGG-[W]WW'), 'MONTH' => $cursor->format('Y-m'),
                'QUARTER' => $cursor->format('Y').'-Q'.$cursor->quarter, 'YEAR' => $cursor->format('Y'), default => $cursor->toDateString(),
            };
            $keys[$key] = $key;
            // Calendar-day iteration avoids Jan 31 / leap-year month overflow.
            $cursor->addDay();
        }

        return array_values($keys);
    }

    public function page(Builder $query, array $sorts, string $default = 'date'): array
    {
        $page = max(1, (int) ($this->input['detailPage'] ?? 1));
        $size = max(1, min(200, (int) ($this->input['detailPageSize'] ?? 20)));
        $total = DB::query()->fromSub(clone $query, 'report_rows')->count();
        $sort = $sorts[$this->input['detailSortField'] ?? $default] ?? $sorts[$default];
        $direction = ($this->input['detailSortDirection'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return ['rows' => $query->orderBy($sort, $direction)->orderBy('id')->forPage($page, $size)->get()->map(fn ($r) => (array) $r)->all(),
            'pagination' => ['currentPage' => $page, 'perPage' => $size, 'total' => $total, 'lastPage' => max(1, (int) ceil($total / $size))]];
    }

    public function previous(): self
    {
        $days = (int) $this->from->diffInDays($this->until);

        return new self(array_replace($this->input, ['dateFrom' => $this->from->copy()->setTimezone($this->timezone)->subDays($days)->toDateString(),
            'dateTo' => $this->from->copy()->setTimezone($this->timezone)->subDay()->toDateString()]));
    }
}
