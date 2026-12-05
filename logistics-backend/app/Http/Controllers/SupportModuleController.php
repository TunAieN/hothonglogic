<?php

namespace App\Http\Controllers;

use App\Models\CnPackage;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\VnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Support\CaseModuleService;
use App\Services\Support\SupportCaseService;
use App\Services\Support\WarehouseCaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SupportModuleController extends Controller
{
    public function link(Request $r, int $case, CaseModuleService $modules, SupportCaseService $cases)
    {
        app(PermissionService::class)->authorize($r->user(), 'support_cases.read');
        $data = $r->validate(['related_id' => 'required|integer|min:1']);
        $base = $cases->scope(SupportCase::query(), $r->user());
        $source = (clone $base)->findOrFail($case);
        $target = (clone $base)->findOrFail($data['related_id']);
        $modules->link($source, $target, $r->user());

        return response()->json(['ok' => true, 'related_cases' => $modules->related($source, $r->user())]);
    }

    public function store(Request $r, SupportCaseService $cases, PermissionService $permissions)
    {
        $permissions->authorize($r->user(), 'support_cases.read');
        $permissions->authorize($r->user(), 'support_cases.update');
        if ($r->input('type') === 'vn_warehouse' && $r->input('category') === 'missing_package') {
            $permissions->authorize($r->user(), 'support_cases.vn_warehouse.read');
            $data = $r->validate(['receipt_id' => 'required|integer|min:1', 'support_id' => 'nullable|integer|min:1', 'observed_problem' => 'required|accepted']);

            return DB::transaction(function () use ($data, $r) {
                $support = ! empty($data['support_id']) ? SupportCase::findOrFail($data['support_id']) : null;
                if ($support) {
                    app(SupportCaseService::class)->authorize($r->user(), $support);
                }
                $incidents = collect(app(WarehouseCaseService::class)->syncReceipt($data['receipt_id']));
                $case = $support ? $incidents->firstWhere('order_id', $support->order_id) : $incidents->first();
                abort_unless($case, 422, 'Phiếu nguồn chưa ghi nhận thiếu kiện phù hợp. Đang quét thông thường không tạo sự cố.');
                if ($support) {
                    app(CaseModuleService::class)->link($support, $case, $r->user());
                }

                return response()->json(['id' => $case->id, 'code' => $case->code, 'reused' => ! $case->wasRecentlyCreated, 'incident_ids' => $incidents->pluck('id')], $case->wasRecentlyCreated ? 201 : 200);
            });
        }
        $data = $r->validate(['type' => ['required', Rule::in(['cn_warehouse', 'vn_warehouse', 'support'])], 'department' => ['required', Rule::in(['china_warehouse', 'vietnam_warehouse', 'sales', 'operations'])], 'category' => ['required', Rule::in(['tracking_mismatch', 'missing_package', 'missing', 'wrong_sku', 'damaged', 'transport_loss', 'shop_shortage', 'shop_wrong'])], 'title' => 'required|string|min:5|max:255', 'description' => 'required|string|min:20|max:10000', 'observed_problem' => 'required|accepted', 'detected_at' => 'required|date|before_or_equal:now', 'order_id' => 'nullable|integer|min:1', 'package_id' => 'nullable|integer|min:1', 'support_id' => 'nullable|integer|min:1', 'idempotency_key' => 'required|uuid']);
        $permissions->authorize($r->user(), 'support_cases.'.$data['type'].'.read');
        abort_unless(in_array('all', $r->user()->role?->permissions ?? [], true) || $r->user()->department === 'customer_service' || $r->user()->department === $data['department'], 403, 'Chỉ CSKH hoặc bộ phận phát hiện ghi nhận sự cố này.');
        abort_unless(($data['type'] === 'cn_warehouse' && $data['department'] === 'china_warehouse') || ($data['type'] === 'vn_warehouse' && $data['department'] === 'vietnam_warehouse') || ($data['type'] === 'support' && in_array($data['department'], ['sales', 'operations'], true)), 422, 'Loại nguồn và bộ phận phát hiện chưa khớp.');

        return DB::transaction(function () use ($data, $r, $cases, $permissions) {
            $source = null;
            $order = null;
            $sourceColumn = null;
            if (in_array($data['type'], ['cn_warehouse', 'vn_warehouse'], true)) {
                abort_unless(! empty($data['package_id']), 422, 'Chọn kiện nguồn đã ghi nhận sự cố; kiểm tra thông thường không tạo sự cố.');
                $sourceColumn = $data['type'] === 'cn_warehouse' ? 'cn_package_id' : 'vn_package_id';
                $source = ($data['type'] === 'cn_warehouse' ? CnPackage::query() : VnPackage::query())->lockForUpdate()->findOrFail($data['package_id']);
                $order = $data['type'] === 'cn_warehouse' ? $source->order : $source->cnPackage?->order;
                abort_if(! empty($data['order_id']) && $order?->id !== $data['order_id'], 422, 'Kiện không thuộc đơn đã chọn.');
            } else {
                $permissions->authorize($r->user(), 'orders.read');
                $order = Order::lockForUpdate()->findOrFail($data['order_id'] ?? 0);
            }
            // Lock the source before deduplication. Reuse warehouse cases, including
            // records created before the module split, without changing their type.
            $existing = $sourceColumn ? SupportCase::where($sourceColumn, $source->id)->where('type', $data['type'])->where('category', $data['category'])->oldest('id')->first() : null;
            $key = 'incident:'.$data['type'].':'.$data['category'].':'.($source?->id ?? $order->id);
            $existing ??= SupportCase::where('source_key', $key)->first();
            if ($existing) {
                $cases->authorize($r->user(), $existing, 'read');
                $case = $existing;
            } else {
                $record = array_intersect_key($data, array_flip(['type', 'category', 'title', 'description', 'idempotency_key']));
                $record += ['source_key' => $key, 'order_id' => $order?->id];
                if ($sourceColumn) {
                    $record[$sourceColumn] = $source->id;
                }
                $case = $cases->create($record, $r->user(), $order?->customer_id, null);
                $case->update(['department' => $data['department']]);
                $cases->record($case, 'incident_observed', ['detected_at' => $data['detected_at'], 'department' => $data['department'], 'source_id' => $source?->id, 'source_type' => $data['type']], $r->user()->id, null, true);
            }
            if (! empty($data['support_id'])) {
                app(CaseModuleService::class)->link(SupportCase::findOrFail($data['support_id']), $case, $r->user());
            }

            return response()->json(['id' => $case->id, 'code' => $case->code, 'reused' => (bool) $existing], $existing ? 200 : 201);
        });
    }
}
