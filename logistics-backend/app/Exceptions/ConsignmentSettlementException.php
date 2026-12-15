<?php

namespace App\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ConsignmentSettlementException extends HttpException implements ClientAware, ProvidesExtensions
{
    public function isClientSafe(): bool
    {
        return true;
    }

    public function getExtensions(): array
    {
        return ['code' => 'CONSIGNMENT_SETTLEMENT_BLOCKED', 'category' => 'validation', 'status' => $this->getStatusCode()];
    }
}
