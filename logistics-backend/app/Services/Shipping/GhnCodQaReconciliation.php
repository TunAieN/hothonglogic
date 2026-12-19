<?php

namespace App\Services\Shipping;

use App\Models\AuditLog;
use App\Models\CustomerPaymentIntent;
use App\Models\DeliveryRequest;
use App\Models\GhnStagingDispatch;
use App\Models\PaymentCollectionAuthorization;
use App\Models\PaymentTransaction;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Models\VnPackage;
use App\Services\Auth\PermissionService;
use App\Services\Payments\VipCodPolicy;
use App\Support\BusinessWriteGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnCodQaReconciliation
{
    private const BATCHES = 'ghn_cod_qa_settlements';

    private const LINES = 'ghn_cod_qa_settlement_lines';

    public const PAYMENT_METHOD = 'ghn_cod_qa';

    public function enabled(): bool
    {
        return config('payment_collection.ghn_cod_qa_reconciliation') === true
            && GhnStagingEnvironment::enabled()
            && DB::getDefaultConnection() === 'mysql'
            && (int) DB::connection()->getConfig('port') === 3311
            && DB::connection()->getDatabaseName() === 'logistics_system_test'
            && DB::connection()->getConfig('username') === 'viettrung_qa_runner'
            && Schema::hasTable(self::BATCHES);
    }

    public function overview(): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false, 'can_post_payments' => false, 'batches' => [], 'dispatches' => [], 'held' => []];
        }
        $dispatches = DB::table('ghn_staging_dispatches as dispatch')
            ->leftJoin(self::LINES.' as line', 'line.dispatch_id', '=', 'dispatch.id')
            ->leftJoin(self::BATCHES.' as batch', 'batch.id', '=', 'line.settlement_id')
            ->whereNotNull('dispatch.order_code')->orderByDesc('dispatch.id')->limit(100)
            ->get(['dispatch.id', 'dispatch.order_code', 'dispatch.carrier_status', 'dispatch.carrier_cod_state', 'dispatch.cod_vnd',
                'batch.status as settlement_status']);
        $batches = DB::table(self::BATCHES)->orderByRaw("CASE WHEN status = 'disputed' THEN 0 ELSE 1 END")
            ->latest('id')->limit(100)->get();
        $lines = DB::table(self::LINES)->whereIn('settlement_id', $batches->pluck('id'))->orderBy('id')->get()->groupBy('settlement_id');
        foreach ($batches as $batch) {
            $batch->lines = $lines->get($batch->id, []);
        }
        $held = app(VipCodPolicy::class)->activeExposureQuery()->whereNotNull('vip_cod_snapshot')
            ->with('voucher:id,voucher_code')->latest('id')->limit(100)->get()->map(fn ($case) => [
                'id' => $case->id, 'voucher_code' => $case->voucher->voucher_code, 'approved_vnd' => $case->approved_vnd,
                'shipping_task_id' => $case->shipping_task_id,
            ]);

        return ['enabled' => true, 'can_post_payments' => $this->canPostPayments(), 'batches' => $batches, 'dispatches' => $dispatches, 'held' => $held];
    }

    private function canPostPayments(): bool
    {
        return config('payment_collection.ghn_cod_qa_post_payments') === true && Schema::hasColumn(self::LINES, 'payment_transaction_id');
    }

    public function stateFor(int $dispatchId): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        return DB::table(self::LINES.' as line')->join(self::BATCHES.' as batch', 'batch.id', '=', 'line.settlement_id')
            ->where('line.dispatch_id', $dispatchId)->value('batch.status');
    }

    public function recordStatement(User $actor, array $input): object
    {
        $this->authorize($actor);
        $localToday = now('Asia/Ho_Chi_Minh')->toDateString();
        $data = Validator::make($input, [
            'shop_id' => 'required|integer|min:1',
            'statement_reference' => 'required|string|max:100',
            'statement_evidence' => 'required|string|min:8|max:250',
            'period_from' => 'required|date_format:Y-m-d',
            'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from', 'before_or_equal:'.$localToday],
            'lines' => 'required|array|min:1|max:100',
            'lines.*.dispatch_id' => 'required|integer|min:1|distinct',
            'lines.*.gross_vnd' => 'required|integer|min:1|max:50000000',
            'lines.*.fee_vnd' => 'required|integer|min:0|max:50000000',
            'lines.*.adjustment_vnd' => 'required|integer|between:-50000000,50000000',
            'lines.*.adjustment_reason' => 'nullable|string|max:250',
        ])->validate();
        $data['statement_reference'] = mb_strtoupper(trim($data['statement_reference']));

        return $this->write(function () use ($actor, $data) {
            $ordered = collect($data['lines'])->keyBy('dispatch_id')->sortKeys();
            $dispatches = GhnStagingDispatch::query()->whereKey($ordered->keys()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($dispatches->count() === $ordered->count(), 422, 'Danh sách có vận đơn không tồn tại.');
            $lines = [];
            $expected = 0;
            foreach ($ordered as $id => $line) {
                $dispatch = $dispatches[$id];
                $this->assertEvidence($dispatch, (int) $data['shop_id'], $data['period_from'], $data['period_to']);
                abort_if((int) $line['gross_vnd'] !== $dispatch->cod_vnd, 422, 'COD trên bảng kê không khớp vận đơn.');
                abort_if((int) $line['adjustment_vnd'] !== 0 && trim($line['adjustment_reason'] ?? '') === '', 422, 'Khoản điều chỉnh cần lý do.');
                $net = (int) $line['gross_vnd'] - (int) $line['fee_vnd'] + (int) $line['adjustment_vnd'];
                abort_if($net < 0, 422, 'Tiền thực nhận dự kiến theo vận đơn không hợp lệ.');
                $lines[] = $line + ['net_vnd' => $net];
                $expected += $net;
            }
            abort_if($expected <= 0 || $expected > 2_000_000_000, 422, 'Tổng thực nhận của kỳ phải trong giới hạn hợp lệ.');
            $id = DB::table(self::BATCHES)->insertGetId([
                ...collect($data)->except('lines')->all(), 'expected_vnd' => $expected, 'status' => 'awaiting_bank',
                'submitted_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table(self::LINES)->insert(array_map(fn ($line) => $line + ['settlement_id' => $id, 'adjustment_reason' => null], $lines));
            $this->audit($actor, $id, 'statement_recorded', ['statement' => $data, 'expected_vnd' => $expected]);

            return $this->batch($id);
        });
    }

    public function recordBank(User $actor, int $id, array $input): object
    {
        $this->authorize($actor);
        $data = Validator::make($input, [
            'bank_reference' => 'required|string|max:150',
            'bank_evidence' => 'required|string|min:8|max:250',
            'bank_received_at' => ['required', 'date', 'before_or_equal:now', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D'],
            'received_vnd' => 'required|integer|min:1|max:2000000000',
        ])->validate();
        $data['bank_reference'] = mb_strtoupper(trim($data['bank_reference']));

        return $this->write(function () use ($actor, $id, $data) {
            $batch = $this->batch($id, lock: true);
            abort_if(in_array($batch->status, ['reconciled', 'settled'], true), 409, 'Kỳ đối soát đã khóa.');
            abort_if($batch->bank_reference && $batch->bank_reference !== $data['bank_reference'], 409, 'Không thể đổi mã giao dịch đã gắn với bảng kê.');
            $lastTransfer = DB::table(self::LINES)->join('ghn_staging_dispatches', 'ghn_staging_dispatches.id', '=', self::LINES.'.dispatch_id')
                ->where('settlement_id', $id)->max('cod_transferred_at');
            abort_if(! $lastTransfer || Carbon::parse($data['bank_received_at'])->lt(Carbon::parse($lastTransfer, 'UTC')),
                422, 'Thời gian ngân hàng nhận phải sau chứng từ chuyển tiền của hãng.');
            $status = (int) $batch->expected_vnd === (int) $data['received_vnd'] ? 'awaiting_review' : 'disputed';
            DB::table(self::BATCHES)->where('id', $id)->update([
                ...$data, 'bank_received_at' => Carbon::parse($data['bank_received_at'])->utc(),
                'status' => $status, 'bank_recorded_by' => $actor->id, 'updated_at' => now(),
            ]);
            $this->audit($actor, $id, 'bank_evidence_recorded', ['before' => (array) $batch, 'bank' => $data, 'status' => $status]);

            return $this->batch($id);
        });
    }

    public function approve(User $actor, int $id, string $reason): object
    {
        $this->authorize($actor);
        Validator::make(['reason' => $reason], ['reason' => 'required|string|min:10|max:500'])->validate();

        return $this->write(function () use ($actor, $id, $reason) {
            $batch = $this->batch($id, lock: true);
            if (in_array($batch->status, ['reconciled', 'settled'], true)) {
                // Earlier QA batches only released exposure. Never post payments on replay.
                return $this->batch($id);
            }
            abort_unless($this->canPostPayments(), 403, 'Chưa bật tất toán COD hoặc chưa cài đặt migration trên QA.');
            abort_if(in_array((int) $actor->id, [(int) $batch->submitted_by, (int) $batch->bank_recorded_by], true), 403,
                'Cần người duyệt độc lập với người nhập chứng từ.');
            abort_unless($batch->status === 'awaiting_review' && $batch->bank_reference && $batch->bank_evidence
                && (int) $batch->received_vnd === (int) $batch->expected_vnd, 422, 'Kỳ chưa có tiền về đã đối chiếu hoặc còn chênh lệch.');
            $lines = DB::table(self::LINES)->where('settlement_id', $id)->orderBy('dispatch_id')->get();
            abort_if($lines->isEmpty() || $lines->sum('net_vnd') !== (int) $batch->expected_vnd, 409, 'Bảng kê đối soát không còn khớp.');
            $customerIds=PaymentVoucher::whereIn('id',GhnStagingDispatch::whereIn('id',$lines->pluck('dispatch_id'))->select('payment_voucher_id'))->pluck('customer_id')->unique()->sort()->values();
            \App\Models\Customer::whereIn('id',$customerIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($lines as $line) {
                $dispatch = GhnStagingDispatch::query()->lockForUpdate()->findOrFail($line->dispatch_id);
                $this->assertEvidence($dispatch, (int) $batch->shop_id, $batch->period_from, $batch->period_to);
                $voucher = PaymentVoucher::query()->lockForUpdate()->findOrFail($dispatch->payment_voucher_id);
                $case = PaymentCollectionAuthorization::query()->where('payment_voucher_id', $voucher->id)->lockForUpdate()->first();
                $request = $voucher->deliveryRequest()->lockForUpdate()->first();
                $shipment = $dispatch->shipment()->lockForUpdate()->first();
                abort_unless($case?->vip_cod_snapshot && in_array($case->method, VipCodPolicy::METHODS, true)
                    && $case->status === 'approved' && ! $case->vip_cod_released_at
                    && $case->delivered_at && ! $case->returned_at && (int) $case->shipping_task_id === (int) $dispatch->shipping_task_id
                    && (int) $case->customer_id === (int) $voucher->customer_id && (int) $case->approved_vnd === $dispatch->cod_vnd
                    && $request?->delivery_method === DeliveryRequest::METHOD_DELIVERY && $request->status === 'delivered'
                    && (int) $request->customer_id === (int) $voucher->customer_id
                    && (int) $request->shipping_task_id === (int) $dispatch->shipping_task_id
                    && (int) $shipment?->delivery_request_id === (int) $request->id && $shipment?->status === 'delivered'
                    && $voucher->voucher_type !== 'deposit'
                    && in_array($voucher->status, [PaymentVoucher::STATUS_WAITING_PAYMENT, PaymentVoucher::STATUS_PARTIAL_PAID], true)
                    && (int) $line->gross_vnd === $dispatch->cod_vnd && (int) $voucher->remaining_amount === $dispatch->cod_vnd
                    && ! $line->payment_transaction_id,
                    409, 'Khoản giữ COD của vận đơn đã thay đổi hoặc đã xử lý.');
                $payment = $this->postPayment($actor, $batch, $line, $voucher, $dispatch);
                $case->vip_cod_released_at = now();
                $case->save();
                $this->audit($actor, $id, 'qa_exposure_released', ['dispatch_id' => $dispatch->id, 'authorization_id' => $case->id,
                    'cod_vnd' => $dispatch->cod_vnd, 'bank_reference' => $batch->bank_reference, 'payment_transaction_id' => $payment->id]);
            }
            DB::table(self::BATCHES)->where('id', $id)->update([
                'status' => 'settled', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_reason' => $reason, 'updated_at' => now(),
            ]);
            $this->audit($actor, $id, 'qa_settled', ['reason' => $reason]);

            return $this->batch($id);
        });
    }

    private function postPayment(User $actor, object $batch, object $line, PaymentVoucher $voucher, GhnStagingDispatch $dispatch): PaymentTransaction
    {
        abort_if(CustomerPaymentIntent::query()->where('payment_voucher_id', $voucher->id)->where('status', 'pending')
            ->where('expires_at', '>', now())->lockForUpdate()->first(['id']), 409, 'Phiếu còn yêu cầu thanh toán trực tiếp đang hiệu lực.');

        $payment = PaymentTransaction::query()->create([
            'transaction_code' => 'QA-GHN-COD-'.$dispatch->id,
            'payment_voucher_id' => $voucher->id, 'amount' => $dispatch->cod_vnd,
            'payment_method' => self::PAYMENT_METHOD, 'received_at' => $batch->bank_received_at,
            'confirmed_by' => $actor->id, 'confirmation_source' => 'ghn_cod_qa_review',
            'provider' => self::PAYMENT_METHOD, 'provider_transaction_id' => (string) $dispatch->id,
            'verification_details' => [
                'qa_only' => true, 'settlement_id' => $batch->id, 'settlement_line_id' => $line->id, 'dispatch_id' => $dispatch->id,
                'bank_reference' => $batch->bank_reference, 'statement_reference' => $batch->statement_reference,
            ],
            'status' => PaymentTransaction::STATUS_CONFIRMED, 'note' => 'Tất toán COD bằng chứng từ đối chiếu trên QA.',
        ]);
        // COD is the gross customer collection. The bank net and adjustments belong to the settlement line.
        if($voucher->financial_version){
            abort_unless(app(\App\Services\Finance\PaymentAllocationService::class)->receipt($voucher,$payment)===0 && (int)$voucher->remaining_amount===0,409,'COD không khớp nghĩa vụ sau điều chỉnh.');
            $paid=(int)$voucher->transactions()->where('status','confirmed')->sum('amount');
        }else $paid=$voucher->total_amount;
        $voucher->update(['paid_amount' => $paid, 'status' => PaymentVoucher::STATUS_PAID]);
        if($voucher->financial_version)app(\App\Services\Payments\PaymentVoucherService::class)->issueInvoice($voucher->id,enforcePermission:false);
        VnPackage::query()->where('payment_voucher_id', $voucher->id)->update(['payment_status' => 'paid']);
        DB::table(self::LINES)->where('id', $line->id)->update(['payment_transaction_id' => $payment->id]);
        $this->audit($actor, $batch->id, 'qa_cod_payment_posted', ['voucher_id' => $voucher->id, 'payment_transaction_id' => $payment->id,
            'gross_vnd' => $dispatch->cod_vnd, 'net_vnd' => $line->net_vnd]);

        return $payment;
    }

    private function authorize(User $actor): void
    {
        abort_unless($this->enabled(), 403, 'Đối soát COD chỉ mở trên MySQL QA được duyệt.');
        BusinessWriteGuard::assertFinancialEnabled(__METHOD__);
        app(PermissionService::class)->authorize($actor, 'payments.confirm');
        $target = DB::selectOne("SELECT DATABASE() AS db, @@port AS port, SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS account");
        $serverPort = app()->environment('testing') && getenv('GITHUB_ACTIONS') === 'true' ? 3306 : 3311;
        abort_unless($target->db === 'logistics_system_test' && (int) $target->port === $serverPort && $target->account === 'viettrung_qa_runner',
            403, 'Không xác minh được MySQL QA.');
    }

    private function assertEvidence(GhnStagingDispatch $dispatch, int $shop, string $from, string $to): void
    {
        $transfer = $dispatch->getRawOriginal('cod_transferred_at');
        $transferDate = $transfer ? Carbon::parse($transfer, 'UTC')->tz('Asia/Ho_Chi_Minh')->toDateString() : null;
        abort_unless((int) $dispatch->shop_id === $shop && $dispatch->order_code && $dispatch->state === 'created'
            && $dispatch->carrier_status === 'delivered' && $dispatch->carrier_cod_state === 'transferred' && ! $dispatch->partialReturnPending()
            && $dispatch->cod_collected_at && $transferDate && $from <= $transferDate && $transferDate <= $to,
            422, 'Vận đơn chưa có chứng từ GHN chuyển tiền phù hợp với cửa hàng và kỳ được chọn.');
    }

    private function batch(int $id, bool $lock = false): object
    {
        $batch = DB::table(self::BATCHES)->where('id', $id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($batch, 404, 'Không tìm thấy kỳ đối soát.');
        if (! $lock) {
            $batch->lines = DB::table(self::LINES)->where('settlement_id', $id)->orderBy('id')->get();
        }

        return $batch;
    }

    private function write(callable $operation): object
    {
        try {
            return DB::transaction($operation, 3);
        } catch (QueryException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new HttpException(409, 'Bảng kê, giao dịch ngân hàng hoặc vận đơn đã được ghi nhận.');
            }
            throw $error;
        }
    }

    private function audit(User $actor, int $id, string $action, array $details): void
    {
        AuditLog::query()->create(['user_id' => $actor->id, 'entity_type' => 'GhnCodQaSettlement', 'entity_id' => $id,
            'action' => $action, 'after_data' => $details, 'created_at' => now()]);
    }
}
