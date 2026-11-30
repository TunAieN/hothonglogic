<?php

namespace App\GraphQL\Resolvers;

use App\Services\Shipping\GhnCodQaReconciliation;
use GraphQL\Error\UserError;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GhnCodQaReconciliationResolver
{
    public function __construct(private readonly GhnCodQaReconciliation $service) {}

    public function overview(): array
    {
        return $this->service->overview();
    }

    public function statement(mixed $root, array $args): object
    {
        return $this->run(fn () => $this->service->recordStatement(Auth::guard('api')->user(), $args['input']));
    }

    public function bank(mixed $root, array $args): object
    {
        return $this->run(fn () => $this->service->recordBank(Auth::guard('api')->user(), (int) $args['id'], $args['input']));
    }

    public function approve(mixed $root, array $args): object
    {
        return $this->run(fn () => $this->service->approve(Auth::guard('api')->user(), (int) $args['id'], $args['reason']));
    }

    private function run(callable $operation): object
    {
        try {
            return $operation();
        } catch (HttpException $error) {
            throw new UserError($error->getMessage());
        }
    }
}
