<?php

namespace App\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class CnPackageWarehouseException extends HttpException implements ClientAware, ProvidesExtensions
{
    public function isClientSafe(): bool
    {
        return true;
    }

    public function getExtensions(): array
    {
        return ['code' => match ($this->getStatusCode()) {
            401 => 'CN_PACKAGE_UNAUTHENTICATED',
            403 => 'CN_PACKAGE_WAREHOUSE_FORBIDDEN',
            default => 'CN_PACKAGE_WAREHOUSE_MISMATCH',
        }, 'category' => 'validation', 'field' => 'warehouse_id', 'status' => $this->getStatusCode()];
    }
}
