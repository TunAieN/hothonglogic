<?php

namespace App\GraphQL\Resolvers;

use App\Models\ShippingTask;
use App\Services\Auth\PermissionService;
use App\Services\Shipping\GhnCodPilot;
use App\Services\Shipping\GhnStagingDispatchService;
use App\Services\Shipping\GhnStagingSandbox;
use App\Services\Shipping\GhnTaskStagingLabel;
use GraphQL\Error\UserError;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnStagingResolver
{
    public function __construct(private readonly GhnStagingDispatchService $service, private readonly GhnStagingSandbox $sandbox,
        private readonly GhnCodPilot $pilot, private readonly GhnTaskStagingLabel $taskLabel) {}

    public function taskLabel(mixed $root, array $args): array
    {
        return $this->taskLabel->view(ShippingTask::query()->findOrFail($args['task_id']));
    }

    public function manageTaskLabel(mixed $root, array $args): array
    {
        abort_unless(in_array($args['action'], ['sync', 'print'], true), 422,
            'Mở luồng quản lý vận đơn GHN để bổ sung mã cho nhiệm vụ.');
        app(PermissionService::class)->authorize(Auth::guard('api')->user(), 'shipping_tasks.update');

        return $this->run(fn () => $this->taskLabel->manage(
            ShippingTask::query()->findOrFail($args['task_id']), $args['action'], $args['confirmed'], (int) Auth::guard('api')->id(),
            companyPaysDifference: (bool) ($args['company_pays_difference'] ?? false),
        ));
    }

    public function pilotRecords(): array
    {
        return $this->pilot->records();
    }

    public function managePilot(mixed $root, array $args): array
    {
        return $this->run(fn () => $this->pilot->manage($args['id'], $args['action'], (int) Auth::guard('api')->id(), $args['confirmed']));
    }

    public function sandboxStatus(): array
    {
        return $this->sandbox->status();
    }

    public function sandboxVerify(): array
    {
        return $this->sandboxRun('verify', $this->sandbox->verify(...));
    }

    public function sandboxLookup(mixed $root, array $args): array
    {
        return $this->sandboxRun('lookup', fn () => $this->sandbox->lookup($args['code']));
    }

    public function sandboxQuote(mixed $root, array $args): array
    {
        return $this->sandboxRun('quote', fn () => $this->sandbox->quote($args['input']));
    }

    public function sandboxCreate(mixed $root, array $args): array
    {
        return $this->sandboxRun('create', fn () => $this->sandbox->create($args['confirm_test_data'], $args['input']));
    }

    public function sandboxValidateCreate(mixed $root, array $args): bool
    {
        $this->sandboxRun('validate_create', function () use ($args) {
            $this->sandbox->validateCreate($args['input']);

            return [];
        });

        return true;
    }

    private function sandboxRun(string $action, callable $operation): array
    {
        return $this->run(function () use ($action, $operation) {
            $actor = Auth::guard('api')->id();
            $this->sandbox->audit($action, 'started', $actor);
            try {
                $result = $operation();
            } catch (ValidationException $error) {
                $this->sandbox->audit($action, 'invalid_input', $actor);
                throw new UserError('Dữ liệu thử không hợp lệ. Kiểm tra các trường: '.implode(', ', array_keys($error->errors())).'.');
            } catch (HttpException $error) {
                $this->sandbox->audit($action, 'failed_'.$error->getStatusCode(), $actor);
                throw $error;
            }
            $this->sandbox->audit($action, 'success', $actor, $result['order_code'] ?? null);

            return $result;
        });
    }

    public function show(mixed $root, array $args): array
    {
        return $this->service->view((int) $args['task_id']);
    }

    public function submit(mixed $root, array $args): array
    {
        return $this->run(fn () => $this->service->submit((int) $args['task_id']));
    }

    public function sync(mixed $root, array $args): array
    {
        return $this->run(fn () => $this->service->synchronize((int) $args['task_id']));
    }

    public function simulate(mixed $root, array $args): array
    {
        return $this->run(fn () => $this->service->simulate((int) $args['task_id'], $args['step'], $args['received_vnd'] ?? null, $args['deduction_vnd'] ?? null));
    }

    public function receiveReturn(mixed $root, array $args): array
    {
        $data = Validator::make($args, ['evidence' => 'required|string|max:500'])->validate();

        return $this->run(fn () => $this->service->receiveReturned((int) $args['task_id'], $data['evidence']));
    }

    private function run(callable $operation): array
    {
        try {
            return $operation();
        } catch (HttpException $failure) {
            throw new UserError($failure->getMessage());
        }
    }
}
