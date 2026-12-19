<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FeeRateCard;
use App\Services\Auth\PermissionService;
use App\Services\Fees\QuantityFeeCalculator;
use App\Services\Fees\ValueAddedService;
use App\Services\Orders\ValueAddedCatalogue;
use App\Support\BusinessWriteGuard;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ValueAddedRateController extends Controller
{
    public function __construct(private PermissionService $permissions, private QuantityFeeCalculator $calculator) {}

    public function index(Request $request): array
    {
        $this->permissions->authorize($request->user(), 'purchase_fees.read');
        abort_unless(Schema::hasColumn('fee_rate_cards', 'quantity_rules'), 503, 'Chưa triển khai cấu trúc bảng giá dịch vụ gia tăng.');
        $codes = $request->boolean('history')
            ? array_diff(ValueAddedService::CODES, ValueAddedCatalogue::OFFERED)
            : ValueAddedCatalogue::OFFERED;
        $services = DB::table('fee_services')->whereIn('code', $codes)->get()
            ->map(function ($service) {
                if (! in_array($service->code, ValueAddedCatalogue::OFFERED, true)) $service->is_active = false;
                return $service;
            });

        return ['services' => $services, 'cards' => FeeRateCard::whereIn('service_id', $services->pluck('id'))->orderByDesc('id')->get()->map(fn ($c) => $c->toArray()
            + ['rules' => json_decode($c->getRawOriginal('quantity_rules') ?? 'null', true, flags: JSON_THROW_ON_ERROR)])];
    }

    public function save(Request $request): FeeRateCard
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->permissions->authorize($request->user(), 'purchase_fees.update');
        $data = $request->validate(['id' => 'nullable|integer', 'service_id' => 'required|integer', 'name' => 'required|string|max:255',
            'effective_from' => 'required|date', 'effective_to' => 'nullable|date|after:effective_from', 'rules' => 'required|array']);
        $this->validRules($data['rules']);

        return DB::transaction(function () use ($request, $data) {
            $service = DB::table('fee_services')->whereIn('code', ValueAddedCatalogue::OFFERED)->where('id', $data['service_id'])->lockForUpdate()->first();
            abort_unless($service, 422, 'Dịch vụ này không nhận bảng giá mới.');
            $card = isset($data['id']) ? FeeRateCard::lockForUpdate()->findOrFail($data['id']) : new FeeRateCard;
            abort_if($card->exists && ($card->status !== 'draft' || $card->service_id !== $service->id), 409, 'Chỉ sửa bản nháp đúng dịch vụ.');
            $before = $card->exists ? $card->toArray() : null;
            $card->fill(collect($data)->only(['name', 'effective_from', 'effective_to'])->all() + ['service_id' => $service->id, 'quantity_rules' => json_encode($data['rules'], JSON_THROW_ON_ERROR)]);
            if (! $card->exists) {
                $card->fill(['version' => ((int) FeeRateCard::where('service_id', $service->id)->max('version')) + 1,
                    'calculation_method' => 'quantity_rules', 'status' => 'draft', 'created_by' => $request->user()->id]);
            }
            $card->save();
            $this->audit($request, $card, 'vas_rate_draft_saved', $before);

            return $card;
        }, 3);
    }

    public function service(Request $request, int $service): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->permissions->authorize($request->user(), 'purchase_fees.update');
        $data = $request->validate(['name' => 'required|string|max:255', 'description' => 'nullable|string|max:2000', 'is_active' => 'required|boolean']);

        return DB::transaction(function () use ($request, $service, $data) {
            $row = DB::table('fee_services')->whereIn('code', ValueAddedCatalogue::OFFERED)->where('id', $service)->lockForUpdate()->first();
            abort_unless($row, 404);
            DB::table('fee_services')->where('id', $service)->update($data + ['updated_at' => now()]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'vas_service_updated', 'entity_type' => 'FeeService', 'entity_id' => $service,
                'before_data' => (array) $row, 'after_data' => $data, 'created_at' => now()]);

            return (array) DB::table('fee_services')->where('id', $service)->first();
        }, 3);
    }

    public function transition(Request $request, int $card): FeeRateCard
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $this->permissions->authorize($request->user(), 'purchase_fees.publish');
        $data = $request->validate(['action' => 'required|in:publish,retire']);

        return DB::transaction(function () use ($request, $card, $data) {
            $serviceId = FeeRateCard::findOrFail($card)->service_id;
            $service = DB::table('fee_services')->whereIn('code', ValueAddedService::CODES)->where('id', $serviceId)->lockForUpdate()->first();
            abort_unless($service, 422, 'Không thay đổi biểu phí mua hộ qua màn hình dịch vụ gia tăng.');
            $rate = FeeRateCard::lockForUpdate()->findOrFail($card);
            $before = $rate->toArray();
            if ($data['action'] === 'publish') {
                abort_unless(in_array($service->code, ValueAddedCatalogue::OFFERED, true), 422, 'Dịch vụ này đã ngừng cung cấp.');
                abort_unless($rate->status === 'draft', 409, 'Chỉ công bố bản nháp.');
                $this->validRules(json_decode($rate->getRawOriginal('quantity_rules'), true, flags: JSON_THROW_ON_ERROR));
                abort_if($rate->effective_to && $rate->effective_to->lte(now()), 422, 'Bảng giá đã hết hạn.');
                $overlap = FeeRateCard::where('service_id', $serviceId)->where('status', 'published')->whereKeyNot($card)
                    ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $rate->effective_from))
                    ->when($rate->effective_to, fn ($q) => $q->where('effective_from', '<', $rate->effective_to))->get()
                    ->contains(fn ($other) => ! ValueAddedService::distinctWoodMethods($service->code,
                        json_decode($rate->quantity_rules, true, flags: JSON_THROW_ON_ERROR),
                        json_decode($other->quantity_rules, true, flags: JSON_THROW_ON_ERROR)));
                abort_if($overlap, 409, 'Có phiên bản khác chồng thời gian hiệu lực.');
                $rate->update(['status' => 'published', 'approved_by' => $request->user()->id, 'approved_at' => now()]);
            } else {
                abort_unless($rate->status === 'published', 409, 'Chỉ ngừng bản đã công bố.');
                $rate->update(['status' => 'retired']);
            }
            $this->audit($request, $rate, 'vas_rate_'.$data['action'], $before);

            return $rate;
        }, 3);
    }

    public function preview(Request $request): array
    {
        $this->permissions->authorize($request->user(), 'purchase_fees.read');
        $data = $request->validate(['card_id' => 'required|integer', 'quantities' => 'present|array']);
        $card = FeeRateCard::findOrFail($data['card_id']);
        abort_unless(DB::table('fee_services')->whereIn('code', ValueAddedService::CODES)->where('id', $card->service_id)->exists(), 422);
        $rules = json_decode($card->getRawOriginal('quantity_rules'), true, flags: JSON_THROW_ON_ERROR);
        try {
            return $this->calculator->calculate($rules, $data['quantities']) + ['rate_card_id' => $card->id, 'version' => $card->version];
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['quantities' => $e->getMessage()]);
        }
    }

    private function validRules(array $rules): void
    {
        try {
            $this->calculator->validate($rules);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['rules' => $e->getMessage()]);
        }
    }

    private function audit(Request $request, FeeRateCard $card, string $action, ?array $before): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => $action, 'entity_type' => 'FeeRateCard', 'entity_id' => $card->id,
            'before_data' => $before, 'after_data' => $card->toArray(), 'created_at' => now()]);
    }
}
