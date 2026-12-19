<?php

namespace App\GraphQL\Resolvers;

use App\Models\ShippingTask;
use App\Services\Auth\PermissionService;
use App\Services\Shipping\GhnTaskStagingLabel;
use App\Services\Shipping\ShippingDispatchDraft;
use App\Services\Shipping\ShippingTaskService;
use GraphQL\Error\UserError;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ShippingTaskResolver
{
    public function __construct(
        private readonly ShippingTaskService $service,
        private readonly GhnTaskStagingLabel $labels,
        private readonly PermissionService $permissions,
        private readonly ShippingDispatchDraft $drafts,
    ) {}

    public function queue($_, array $args): array
    {
        return $this->service->queue(
            $args['filter'] ?? [],
            max(1, (int) ($args['page'] ?? 1)),
            min(100, max(1, (int) ($args['first'] ?? 10))),
        );
    }

    public function queueOptions($_, array $args): array
    {
        return $this->service->queueOptions($args['order_ids'] ?? []);
    }

    public function options(): array
    {
        return $this->service->options();
    }

    public function ghnPreview($_, array $args): array
    {
        try {
            $preview = $this->service->ghnPreview($args['input'] ?? []);
            if (! $this->permissions->allows(Auth::user(), 'ghn_staging.simulate')) {
                $preview['ghn_blocking_reasons'][] = 'Tài khoản thiếu quyền gửi vận đơn GHN Staging.';
                $preview['can_create_ghn_order'] = false;
            }

            return $preview;
        } catch (HttpException $exception) {
            throw new UserError($exception->getMessage());
        }
    }

    public function shippingContext($_, array $args): array
    {
        return $this->service->shippingContext($args['order_ids']);
    }

    public function tasks($_, array $args): array
    {
        return $this->service->tasks(
            $args['filter'] ?? [],
            max(1, (int) ($args['page'] ?? 1)),
            min(100, max(1, (int) ($args['first'] ?? 10))),
        );
    }

    public function task($_, array $args): array
    {
        return $this->service->task($args['id']);
    }

    public function slips($_, array $args): array
    {
        return $this->service->slips(
            $args['filter'] ?? [],
            max(1, (int) ($args['page'] ?? 1)),
            min(100, max(1, (int) ($args['first'] ?? 10))),
        );
    }

    public function slip($_, array $args): array
    {
        return $this->service->slip($args['id']);
    }

    public function create($_, array $args): array
    {
        $input = $args['input'] ?? [];
        try {
            abort_if(isset($input['ghn_confirmation_key']) || (GhnTaskStagingLabel::available() && ($input['delivery_method'] ?? null) === 'door_delivery'
                && ($input['carrier_code'] ?? null) === 'ghn'), 422, 'Cần cấp mã GHN ở bước 2 và dùng hồ sơ đó để xác nhận nhiệm vụ.');
            $task = $this->service->create($input);
        } catch (HttpException $exception) {
            throw new UserError($exception->getMessage());
        }

        return $this->creationResult($task, null);
    }

    public function dispatchDraft($_, array $args): ?array
    {
        return $this->drafts->find($args['order_ids'], (int) Auth::id());
    }

    public function issueDispatchDraft($_, array $args): array
    {
        return $this->runDraft(function () use ($args) {
            $this->permissions->authorize(Auth::user(), 'ghn_staging.simulate');

            return $this->drafts->issue($args['input'], (int) Auth::id(), $args['retry'] ?? false);
        });
    }

    public function finishDispatchDraft($_, array $args): array
    {
        return $this->runDraft(function () use ($args) {
            ['task' => $task, 'recovered' => $recovered] = $this->drafts->finish(
                $args['id'], (int) Auth::id(), $this->service, $args['planned_date'] ?? null,
            );

            return $this->creationResult($task, $this->labels->view($task), recovered: $recovered);
        });
    }

    public function recoverLegacyDispatchLabel($_, array $args): array
    {
        return $this->runDraft(function () use ($args) {
            $this->permissions->authorize(Auth::user(), 'ghn_staging.simulate');
            abort_unless(in_array($args['action'], ['quote', 'create'], true), 422, 'Thao tác phục hồi không hợp lệ.');
            $task = ShippingTask::query()->findOrFail($args['task_id']);

            return $this->labels->manage($task, $args['action'], $args['confirmed'], (int) Auth::id(),
                companyPaysDifference: (bool) ($args['company_pays_difference'] ?? false));
        });
    }

    public function cancelDispatchDraft($_, array $args): array
    {
        return $this->runDraft(function () use ($args) {
            $this->permissions->authorize(Auth::user(), 'ghn_staging.simulate');

            return $this->drafts->cancel($args['id'], (int) Auth::id(), $this->service);
        });
    }

    private function runDraft(callable $action): array
    {
        try {
            return $action();
        } catch (HttpException $error) {
            throw new UserError($error->getMessage() ?: 'Không tìm thấy hồ sơ chuẩn bị GHN.');
        }
    }

    public function recoveredCreation($_, array $args): ?array
    {
        $task = $this->service->creationTask($args['confirmation_key']);

        return $task ? $this->creationResult($task, $this->labels->view($task), recovered: true) : null;
    }

    private function creationResult(ShippingTask $task, ?array $label, bool $recovered = false): array
    {
        return [
            'task' => $this->service->presentTask($task, withDetails: $label !== null),
            'message' => $task->status === ShippingTask::STATUS_CANCELLED ? 'Nhiệm vụ xuất hàng đã hủy'
                : ($recovered ? 'Đã khôi phục kết quả xác nhận' : 'Tạo nhiệm vụ xuất hàng thành công'),
            'recovered' => $recovered,
            'ghn_order_code' => $label['order_code'] ?? null,
            'ghn_error' => null,
            'ghn_label' => $label,
        ];
    }

    public function updateStatus($_, array $args): array
    {
        return $this->runDraft(function () use ($args) {
            $task = $this->service->updateStatus(
                $args['id'], $args['status'], $args['note'] ?? $args['evidence'] ?? null,
                $args['warehouse_confirmed'] ?? false, $args['reason'] ?? null,
            );
            if ($task['status'] === 'cancelled') {
                $task['dispatch_outcome'] = $this->service->cancellationOutcome((int) $task['id']);
            }

            return $task;
        });
    }

    public function updatePackages($_, array $args): array
    {
        return $this->runDraft(fn () => $this->service->updatePackages(
            (int) $args['id'], $args['action'], $args['package_ids'], $args['evidence'] ?? '', $args['inspection_passed'] ?? false,
        ));
    }
}
