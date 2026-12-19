<?php

namespace App\Services\Shipping;

use App\Models\Order;
use App\Models\ShippingTask;
use App\Support\BusinessWriteGuard;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ShippingDispatchDraft
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly ShippingTaskGhnPreviewService $preview,
        private readonly DispatchEligibilityService $eligibility,
        private readonly GhnTaskStagingLabel $labels,
        private readonly GhnClient $client,
    ) {}

    public function find(array $orderIds, int $actor): ?array
    {
        $ids = $this->ids($orderIds);
        foreach ($this->records() as $record) {
            if ($record['actor'] === $actor && $record['order_ids'] === $ids
                && ! in_array($record['state'], ['cancelled', 'confirmed'], true) && ! $this->linkedTaskId($record)) {
                return $this->result($record);
            }
        }

        return null;
    }

    public function historicalRecipient(int $taskId, array $creation): array
    {
        $id = $creation['ghn_confirmation_key'] ?? '';
        if (! Str::isUuid($id)) {
            return [];
        }
        $record = $this->read($id);
        $label = $creation['ghn_label'] ?? [];
        if ((int) ($record['task_id'] ?? 0) !== $taskId || empty($label['order_code'])
            || ($record['order_code'] ?? null) !== $label['order_code']
            || ($record['client_order_code'] ?? null) !== ($label['client_order_code'] ?? null)) {
            return [];
        }
        $payload = json_decode(Crypt::decryptString($record['recipient_payload']), true, flags: JSON_THROW_ON_ERROR);
        $address = [
            'receiver_name' => $payload['to_name'] ?? null,
            'receiver_phone' => $payload['to_phone'] ?? null,
            'full_address' => $payload['to_address'] ?? null,
            'province_name' => $payload['to_province_name'] ?? null,
            'district_name' => $payload['to_district_name'] ?? null,
            'ward_name' => $payload['to_ward_name'] ?? null,
            'district_code' => isset($payload['to_district_id']) ? (string) $payload['to_district_id'] : null,
            'ward_code' => $payload['to_ward_code'] ?? null,
        ];

        return array_fill_keys($record['package_ids'], $address);
    }

    public function issue(array $input, int $actor, bool $retry = false): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);
        $authenticated = app(ShippingTaskService::class)->creationActor();
        abort_unless((int) $authenticated->id === $actor, 403, 'Hồ sơ không thuộc tài khoản đang đăng nhập.');
        $input['delivery_staff_id'] = $authenticated->id;
        abort_unless(GhnTaskStagingLabel::available(), 403, 'GHN Staging chưa được bật.');
        $ids = $this->ids($input['order_ids']);

        return $this->locked(function () use ($ids, $input, $actor, $retry) {
            $existing = $this->find($ids, $actor);
            if ($existing) {
                $record = $this->read($existing['id']);
                $this->assertShop($record);
                if ($record['state'] === 'unknown' || $this->hasCommonCreateError($record) || $record['state'] === 'retry_ready') {
                    $remote = isset($record['pending_order_code'])
                        ? $this->client->stagingOrder($record['pending_order_code'])
                        : $this->labels->findRemote($record['client_order_code']);
                    if ($remote) {
                        $record = $this->labels->withDetail($record, $remote);
                        $record['state'] = ($record['carrier_status'] ?? null) === 'cancel' ? 'cancelled' : 'issued';
                        unset($record['error']);
                        $this->save($record);

                        return $this->result($record);
                    }
                    $canRetry = $this->hasCommonCreateError($record) && ! isset($record['pending_order_code']);
                    // An explicit second action is required after a verified lookup miss.
                    $sendAgain = $retry && $record['state'] === 'retry_ready' && $canRetry;
                    $record['state'] = $canRetry ? 'retry_ready' : 'unknown';
                    $this->save($record);
                    if (! $sendAgain) {
                        return $this->result($record);
                    }
                }
                if (! in_array($record['state'], ['failed', 'retry_ready'], true)) {
                    return $this->result($record);
                }
            }
            abort_if($retry && ($record['state'] ?? null) !== 'retry_ready', 409,
                'Chỉ gửi lại sau khi đã đối chiếu hồ sơ và GHN xác nhận chưa tìm thấy mã.');
            $input = Validator::make($input, [
                'order_ids' => 'required|array|min:1', 'order_ids.*' => 'required|integer|min:1',
                'delivery_staff_id' => ['required', Rule::exists('users', 'id')->where('status', 'active')],
                'carrier_code' => 'required|in:ghn', 'delivery_method' => 'required|in:door_delivery',
                'vn_warehouse_id' => 'required|integer|min:1', 'scheduled_delivery_date' => 'required|date|after_or_equal:today',
                'ghn_service_id' => 'required|integer|min:1', 'ghn_service_type_id' => 'nullable|integer|min:1',
                'service_type' => 'nullable|string|max:100', 'estimated_shipping_fee' => 'required|numeric|min:0',
                'staging_cargo_description' => 'nullable|string|max:500', 'company_pays_ghn_difference' => 'nullable|boolean',
                'note' => 'nullable|string|max:250', 'transport_note' => 'nullable|string|max:1000',
            ])->validate();
            [$packages, $warehouse, $cod] = $this->selection($ids);
            abort_unless((int) $warehouse->id === (int) $input['vn_warehouse_id'], 409, 'Kho xuất đã thay đổi.');
            abort_if($cod > 0 && trim((string) ($input['staging_cargo_description'] ?? '')) === '', 422,
                'Cần mô tả hàng hóa đã kiểm trước khi tạo mã COD.');
            $fingerprint = $this->fingerprint($packages, $cod);
            $this->assertUnreserved($packages, $record['id'] ?? null);
            [$payload, $quote] = $this->labels->preparePayload($packages, $cod, (int) $warehouse->id,
                (int) $input['ghn_service_id'], $input['staging_cargo_description'] ?? '');
            abort_unless((int) $input['estimated_shipping_fee'] === (int) $quote['current_fee'], 409,
                'Cước GHN đã thay đổi. Báo giá lại trước khi tạo mã.');
            $decision = GhnTaskStagingLabel::feeDecision($packages, (float) $quote['current_fee'],
                (bool) ($input['company_pays_ghn_difference'] ?? false));
            $draftId = $record['id'] ?? (string) Str::uuid();
            $reference = $record['client_order_code'] ?? 'VT-STG-TASK-'.strtoupper(substr(hash('sha256', $draftId), 0, 24));
            if (isset($record)) {
                $remote = $retry ? null : $this->labels->findRemote($reference);
                if ($remote) {
                    $record = $this->labels->withDetail($record, $remote);
                    $record['state'] = ($record['carrier_status'] ?? null) === 'cancel' ? 'cancelled' : 'issued';
                    $this->save($record);

                    return $this->result($record);
                }
                abort_unless(hash_equals($record['fingerprint'], $fingerprint)
                    && (int) $record['input']['ghn_service_id'] === (int) $input['ghn_service_id'], 409,
                    'Dữ liệu đã thay đổi sau lần gửi. Cần xử lý hồ sơ cũ trước.');
                abort_if($retry && json_decode(Crypt::decryptString($record['recipient_payload']), true, flags: JSON_THROW_ON_ERROR) !== $payload,
                    409, 'Dữ liệu gửi GHN đã thay đổi. Hãy đối chiếu hồ sơ trước khi tiếp tục.');
            }
            $record = [
                'id' => $draftId, 'actor' => $actor, 'order_ids' => $ids, 'package_ids' => $this->ids($packages->pluck('id')->all()),
                'state' => 'unknown', 'shop_id' => (int) config('services.ghn.shop_id'), 'mode' => 'staging',
                'fingerprint' => $fingerprint, 'snapshot' => true, 'client_order_code' => $reference,
                'input' => array_replace($input, ['order_ids' => $ids, 'ghn_confirmation_key' => $draftId]),
                'quoted_fee_vnd' => (int) $quote['current_fee'], 'fee_difference_vnd' => $decision['ghn_fee_difference_vnd'],
                'cod_vnd' => $cod, 'recipient_payload' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
                'district_id' => $payload['to_district_id'], 'ward_code' => $payload['to_ward_code'],
                'delivery_request_ids' => $quote['delivery_request_ids'], 'expected_delivery_at' => $quote['estimated_delivery_at'],
                'attempted_at' => now()->toISOString(),
            ] + $quote['dimensions'];
            DB::transaction(function () use ($ids, $record, $fingerprint) {
                Order::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
                [$current, , $cod] = $this->selection($ids);
                abort_unless(hash_equals($fingerprint, $this->fingerprint($current, $cod)), 409,
                    'Dữ liệu kiện hoặc phiếu đã thay đổi. Kiểm tra lại trước khi gửi.');
                $this->assertUnreserved($current, $record['id']);
                $this->save($record);
            });
            try {
                $created = $this->client->createTaskStagingOrder($payload + ['client_order_code' => $reference]);
            } catch (HttpException $error) {
                $record['state'] = $error->getStatusCode() === 422 ? 'failed' : 'unknown';
                $record['error'] = $error->getMessage();
                $this->save($record);

                return $this->result($record);
            }
            $code = (string) ($created['order_code'] ?? '');
            if (preg_match('/^[A-Za-z0-9-]{1,50}$/D', $code)) {
                $record['pending_order_code'] = $code;
                $record['state'] = 'unknown';
                $record['created_at'] = now()->toISOString();
                $record['create_fee_vnd'] = isset($created['total_fee']) && is_numeric($created['total_fee']) ? (int) $created['total_fee'] : null;
                $this->save($record);
                try {
                    $record = $this->labels->withDetail($record, $this->client->stagingOrder($code));
                    $record['state'] = $record['carrier_status'] === 'cancel' ? 'cancelled' : 'issued';
                } catch (HttpException $error) {
                    $record['error'] = 'GHN đã phản hồi nhưng chưa đối chiếu được mã. Hãy kiểm tra lại theo mã tham chiếu.';
                }
            } else {
                $record['error'] = 'GHN chưa trả mã hợp lệ. Chỉ tra cứu lại theo mã tham chiếu.';
            }
            $this->save($record);

            return $this->result($record);
        });
    }

    /** @return array{task: ShippingTask, recovered: bool} */
    public function finish(string $id, int $actor, ShippingTaskService $tasks, ?string $plannedDate = null): array
    {
        $authenticated = $tasks->creationActor();
        abort_unless((int) $authenticated->id === $actor, 403, 'Hồ sơ không thuộc tài khoản đang đăng nhập.');
        return $this->locked(function () use ($id, $actor, $tasks, $plannedDate) {
            $record = $this->owned($id, $actor);
            if ($task = $tasks->creationTask($id)) {
                abort_if($task->status === ShippingTask::STATUS_CANCELLED, 409,
                    'Nhiệm vụ của lần xác nhận này đã hủy. Hãy chọn lại kiện từ danh sách chờ xuất.');

                return ['task' => $task, 'recovered' => true];
            }
            $this->assertShop($record);
            abort_unless($record['state'] === 'issued' && ! empty($record['order_code']), 409, 'Hồ sơ chưa có mã GHN hợp lệ.');
            $input = $record['input'];
            if ($plannedDate !== null) {
                $input['scheduled_delivery_date'] = $plannedDate;
            }
            $task = $tasks->create($input, $record);
            $record['task_id'] = $task->id;
            $record['state'] = 'confirmed';
            $this->save($record);

            return ['task' => $task, 'recovered' => false];
        });
    }

    public function cancel(string $id, int $actor, ShippingTaskService $tasks): array
    {
        BusinessWriteGuard::assertEnabled(__METHOD__);

        return $this->locked(function () use ($id, $actor, $tasks) {
            $record = $this->owned($id, $actor);
            $this->assertShop($record);
            abort_if($tasks->creationTask($id), 409, 'Vận đơn đã liên kết nhiệm vụ.');
            if ($record['state'] === 'failed' && ! $this->hasCommonCreateError($record)
                && ! $this->labels->findRemote($record['client_order_code'])) {
                $record['state'] = 'cancelled';
                $this->save($record);

                return $this->result($record);
            }
            abort_unless(in_array($record['state'], ['issued', 'cancellation_pending'], true) && ! empty($record['order_code']),
                409, 'Cần đối chiếu mã GHN trước khi yêu cầu hủy.');
            if ($record['state'] === 'cancellation_pending') {
                $detail = $this->client->stagingOrder($record['order_code']);
                $record = $this->labels->withDetail($record, $detail);
            }
            if (($record['carrier_status'] ?? null) !== 'cancel') {
                $record['state'] = 'cancellation_pending';
                $this->save($record);
                $this->client->cancelTaskStagingOrder($record['order_code']);
            }
            $record['state'] = 'cancelled';
            $record['carrier_status'] = 'cancel';
            unset($record['error']);
            $this->save($record);

            return $this->result($record);
        });
    }

    public function assertUnreserved(Collection $packages, ?string $except = null): void
    {
        $packageIds = $packages->pluck('id')->all();
        foreach ($this->records() as $record) {
            if ($record['id'] === $except || $record['state'] === 'cancelled') {
                continue;
            }
            $overlap = array_values(array_intersect($record['package_ids'], $packageIds));
            if (! $overlap) {
                continue;
            }
            $taskId = $this->linkedTaskId($record);
            $released = $taskId ? DB::table('collection_released_exports as released')
                ->join('exports', 'exports.id', '=', 'released.export_id')
                ->where('exports.shipping_task_id', $taskId)
                ->whereIn('released.vn_package_id', $overlap)->distinct()->count('released.vn_package_id') : 0;
            abort_unless($released === count($overlap), 409,
                'Kiện vẫn thuộc một hồ sơ GHN chưa được giải phóng. Hãy đối chiếu hồ sơ trước khi xuất.');
        }
    }

    private function linkedTaskId(array $record): ?int
    {
        if (isset($record['task_id'])) {
            return (int) $record['task_id'];
        }

        // SQL may have committed before the draft file could be marked confirmed.
        return $record['state'] === 'issued'
            ? app(ShippingTaskService::class)->creationTaskId($record['id'], (int) $record['actor'])
            : null;
    }

    public function fingerprint(Collection $packages, int $cod): string
    {
        $rows = $packages->sortBy('id')->map(function ($p) {
            $v = $p->paymentVoucher;
            $r = $v?->deliveryRequest;

            return [$p->only(['id', 'cn_package_id', 'vn_batch_receipt_id', 'actual_weight', 'actual_length', 'actual_width', 'actual_height']),
                $p->cnPackage?->order_id, $v?->id, $v?->status, $v?->remaining_amount, $v?->items->where('item_type', 'domestic_shipping')->sum('amount'),
                $r?->id, $r?->checkout_selection,
                $r?->delivery_note, $r?->address?->getAttributes()];
        })->values()->all();
        $warehouse = $this->preview->resolveWarehouse($packages);

        return hash('sha256', json_encode([$rows, $warehouse->id, $warehouse->address, $cod, config('services.ghn.mode'),
            config('services.ghn.shop_id'), config('services.ghn.from_district_id'), config('services.ghn.from_ward_code')], JSON_THROW_ON_ERROR));
    }

    private function selection(array $ids): array
    {
        $packages = $this->preview->eligiblePackages($ids);
        abort_unless($ids && $this->ids($packages->pluck('cnPackage.order_id')->all()) === $ids, 422, 'Đơn không còn đủ kiện để xuất.');
        $case = $this->eligibility->allocation($packages, lock: false);
        abort_if($case && ! $this->eligibility->isCod($case), 422, 'Luồng này chỉ áp dụng cho COD hoặc thanh toán trước.');

        return [$packages, $this->preview->resolveWarehouse($packages), (int) ($case?->approved_vnd ?? 0)];
    }

    private function owned(string $id, int $actor): array
    {
        abort_unless(Str::isUuid($id), 404);
        $record = $this->read($id);
        abort_unless(($record['actor'] ?? null) === $actor, 404);

        return $record;
    }

    private function assertShop(array $record): void
    {
        abort_unless(GhnTaskStagingLabel::available() && $record['shop_id'] === (int) config('services.ghn.shop_id'),
            409, 'Cấu hình Shop GHN đã thay đổi. Cần đối chiếu trước khi tiếp tục.');
    }

    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        sort($ids);

        return $ids;
    }

    private function result(array $record): array
    {
        $payload = json_decode(Crypt::decryptString($record['recipient_payload']), true, flags: JSON_THROW_ON_ERROR);

        $state = $record['state'] === 'failed' && $this->hasCommonCreateError($record) ? 'unknown' : $record['state'];
        $error = $state === 'retry_ready'
            ? 'GHN chưa tìm thấy mã tham chiếu. Có thể gửi lại cùng mã sau khi kiểm tra thông tin.'
            : ($record['error'] ?? null);

        return $this->labels->publicFields($record) + ['id' => $record['id'], 'state' => $state,
            'client_order_code' => $record['client_order_code'], 'error' => $error,
            'task_id' => $record['task_id'] ?? null, 'input' => json_encode($record['input'], JSON_THROW_ON_ERROR),
            'shop_id' => $record['shop_id'], 'pickup_address' => $payload['from_address'],
            'recipient_name' => $payload['to_name'], 'recipient_phone' => $payload['to_phone'],
            'recipient_address' => $payload['to_address'], 'recipient_district' => (string) $payload['to_district_id'],
            'recipient_ward' => (string) $payload['to_ward_code']];
    }

    private function hasCommonCreateError(array $record): bool
    {
        return str_ends_with($record['error'] ?? '', '(SERVER_ERR_COMMON).');
    }

    private function records(): iterable
    {
        foreach (glob($this->directory().'/*.json') ?: [] as $path) {
            yield json_decode($this->files->get($path), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    private function directory(): string
    {
        return storage_path('app/private/ghn-dispatch-drafts');
    }

    private function read(string $id): array
    {
        $path = $this->directory().'/'.$id.'.json';

        return $this->files->exists($path) ? json_decode($this->files->get($path), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private function save(array $record): void
    {
        $record['updated_at'] = now()->toISOString();
        $this->files->replace($this->directory().'/'.$record['id'].'.json', json_encode($record, JSON_THROW_ON_ERROR), 0600);
    }

    private function locked(callable $action): mixed
    {
        $this->files->ensureDirectoryExists($this->directory(), 0700);
        $file = fopen($this->directory().'/.lock', 'c');
        abort_if($file === false, 503, 'Chưa mở được kho hồ sơ chuẩn bị GHN.');
        try {
            abort_unless(flock($file, LOCK_EX), 503, 'Chưa khóa được hồ sơ chuẩn bị GHN.');

            return $action();
        } finally {
            fclose($file);
        }
    }
}
