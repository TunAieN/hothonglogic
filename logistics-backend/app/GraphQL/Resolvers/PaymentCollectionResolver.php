<?php

namespace App\GraphQL\Resolvers;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentVoucher;
use App\Services\Auth\PermissionService;
use App\Services\Payments\PaymentCollectionService;
use App\Services\Payments\VipCodPolicy;
use App\Services\Shipping\DispatchEligibilityService;
use App\Support\BusinessWriteGuard;
use GraphQL\Error\UserError;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PaymentCollectionResolver
{
    public function __construct(
        private readonly PaymentCollectionService $service,
        private readonly PermissionService $permissions,
        private readonly DispatchEligibilityService $dispatch,
        private readonly VipCodPolicy $vipCod,
    ) {}

    public function show(mixed $root, array $args): array
    {
        $voucher = PaymentVoucher::query()->findOrFail($args['voucher_id']);
        $case = $this->service->installed() ? $voucher->collectionAuthorization()->first() : null;
        $view = $this->service->present($voucher, $case);
        $view['can_request'] = ! $view['checkout_method'] && $this->allows('payment_collection.request');
        $view['can_decide'] = $case && $this->allows(match ($case->method) {
            'postpaid' => 'payment_collection.approve_credit',
            'pickup' => 'payment_collection.approve_pickup',
            default => 'payment_collection.approve_cod',
        });
        $view['can_handover'] = $case?->method === 'pickup' && $this->allows('payment_collection.handover_pickup');
        $view['can_report_failure'] = $case?->method === 'postpaid' && $this->allows('payment_collection.report_delivery');
        $view['can_receive_return'] = $case?->method === 'postpaid' && $this->allows('payment_collection.receive_return');
        $view['features_enabled'] = $this->service->available() && $this->service->installed();
        $view['dispatch_readiness'] = $this->dispatch->voucherReadiness($voucher, $case);
        $view['policy'] = $view['features_enabled'] && $this->allows('payment_collection.manage_credit')
            ? DB::table('customer_collection_policies')->where('customer_id', $voucher->customer_id)->first()
            : null;

        return $view;
    }

    public function customerPolicy(mixed $root, array $args): array
    {
        $customer = Customer::query()->findOrFail($args['customer_id']);
        $installed = $this->service->installed();
        $checkout = $this->service->checkoutCodAvailability((int) $customer->id);

        return [
            'installed' => $installed,
            'cod_available' => $this->service->carrierAvailable()
                && ($this->service->enabled('cod') || $this->service->enabled('deposit_cod'))
                && $this->service->codLimit() > 0,
            'cod_checkout_reason' => $checkout['reason'],
            'cod_limit_vnd' => $this->service->codLimit(),
            'cod_customer_active' => $customer->status === 'active',
            'postpaid_enabled' => $this->service->enabled('postpaid'),
            'policy' => $installed ? DB::table('customer_collection_policies')->where('customer_id', $customer->id)->first() : null,
            'vip_cod_policy_installed' => $this->vipCod->installed(),
            'vip_cod_carrier_limit_vnd' => $this->vipCod->carrierLimit(),
            'vip_cod' => $checkout['vip_cod'],
            'vip_cod_exception_history' => $this->vipCod->installed() ? AuditLog::query()
                ->where('entity_type', 'Customer')->where('entity_id', $customer->id)->where('action', 'vip_cod_exception_updated')
                ->latest('id')->limit(20)->get()->map(fn (AuditLog $event) => [
                    'id' => $event->id, 'actor_id' => $event->user_id, 'at' => $event->created_at,
                    'limit_vnd' => $event->after_data['cod_exception_vnd'] ?? null,
                    'reason' => $event->after_data['reason'] ?? null,
                ]) : [],
        ];
    }

    public function setVipCodException(mixed $root, array $args): bool
    {
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        $this->permissions->authorize(Auth::user(), 'payment_collection.approve_cod');
        abort_unless($this->vipCod->installed(), 422, 'Chưa cài đặt chính sách COD theo hạng.');
        $data = Validator::make($args, [
            'customer_id' => 'required|integer|min:1', 'reason' => 'required|string|max:500',
            'limit_vnd' => 'nullable|required_with:until|integer|min:1|max:'.$this->vipCod->carrierLimit(),
            'until' => 'nullable|required_with:limit_vnd|date|after:now',
        ])->validate();

        return DB::transaction(function () use ($data) {
            Customer::query()->lockForUpdate()->findOrFail($data['customer_id']);
            $query = DB::table('customer_collection_policies')->where('customer_id', $data['customer_id']);
            $old = $query->lockForUpdate()->first();
            abort_unless($old, 422, 'Cần lưu chính sách thanh toán của khách trước.');
            $new = ['cod_exception_vnd' => $data['limit_vnd'] ?? null, 'cod_exception_until' => $data['until'] ?? null];
            $query->update([...$new, 'updated_at' => now()]);
            AuditLog::query()->create([
                'user_id' => Auth::id(), 'entity_type' => 'Customer', 'entity_id' => $data['customer_id'],
                'action' => 'vip_cod_exception_updated', 'before_data' => array_intersect_key((array) $old, $new),
                'after_data' => $new + ['reason' => $data['reason']], 'created_at' => now(),
            ]);

            return true;
        }, 3);
    }

    public function reviews(mixed $root, array $args): array
    {
        if (! $this->service->installed()) {
            return ['enabled' => false, 'rows' => [], 'total' => 0];
        }
        $page = PaymentCollectionAuthorization::query()->with('voucher.customer')
            ->when($args['method'] ?? null, fn ($query, $method) => $query->where('method', $method))
            ->when($args['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($args['overdue'] ?? false, fn ($query) => $query->where('due_at', '<', now())
                ->whereHas('voucher', fn ($voucher) => $voucher->whereRaw(PaymentVoucher::REMAINING_VND_SQL.' > 0')))
            ->latest('id')->paginate(20, ['*'], 'page', max(1, (int) ($args['page'] ?? 1)));

        return [
            'enabled' => $this->service->available() || PaymentCollectionAuthorization::query()->exists(),
            'total' => $page->total(),
            'rows' => $page->map(fn (PaymentCollectionAuthorization $case) => [
                'voucher_id' => (string) $case->payment_voucher_id,
                'voucher_code' => $case->voucher->voucher_code,
                'customer_name' => $case->voucher->customer?->name,
                'method' => $case->method,
                'status' => $case->status,
                'remaining_vnd' => $case->voucher->remaining_amount,
                'due_at' => $case->due_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function request(mixed $root, array $args): array
    {
        return $this->result($this->service->request((int) $args['voucher_id'], $args['method']));
    }

    public function decide(mixed $root, array $args): array
    {
        $data = Validator::make($args, ['reason' => 'required|string|max:500'])->validate();

        try {
            return $this->result($this->service->decide((int) $args['voucher_id'], $args['action'], $data['reason']));
        } catch (HttpException $error) {
            throw new UserError($error->getMessage());
        }
    }

    public function recheckCheckoutCod(mixed $root, array $args): array
    {
        $view = $this->show(null, $args);
        if ($view['checkout_method'] !== 'cod' || ($view['authorization']['method'] ?? null) !== 'cod') {
            throw new UserError('Phiếu không có yêu cầu COD có thể kiểm tra lại.');
        }
        if (! $view['can_recheck_checkout']) {
            if ($view['authorization']['status'] === 'approved') {
                return $view;
            }
            throw new UserError('Phiếu không có yêu cầu COD có thể kiểm tra lại.');
        }
        if ($view['cod_block_reasons'] !== []) {
            return $view;
        }

        return $this->decide(null, $args + ['action' => 'approve', 'reason' => 'Kiểm tra lại điều kiện COD của phiếu']);
    }

    public function policy(mixed $root, array $args): bool
    {
        $data = Validator::make($args, ['credit_limit_vnd' => 'required|integer|min:0|max:9999999999999', 'payment_term_days' => 'required|integer|min:0|max:365'])->validate();
        $this->service->setPolicy((int) $args['customer_id'], $args['cod_allowed'], (int) $data['credit_limit_vnd'], (int) $data['payment_term_days']);

        return true;
    }

    public function pickup(mixed $root, array $args): array
    {
        $data = Validator::make($args, [
            'code' => 'required|alpha_num|size:16', 'recipient' => 'required|string|max:200', 'evidence' => 'required|string|max:500',
        ])->validate();

        return $this->result($this->service->pickup((int) $args['voucher_id'], $data['code'], $data['recipient'], $data['evidence']));
    }

    public function exception(mixed $root, array $args): array
    {
        $data = Validator::make($args, ['evidence' => 'required|string|max:500'])->validate();

        return $this->result($this->service->recordDeliveryException((int) $args['voucher_id'], $args['action'], $data['evidence']));
    }

    private function allows(string $permission): bool
    {
        return $this->permissions->allows(Auth::user(), $permission);
    }

    private function result(PaymentCollectionAuthorization $case): array
    {
        return $this->show(null, ['voucher_id' => $case->payment_voucher_id]);
    }
}
