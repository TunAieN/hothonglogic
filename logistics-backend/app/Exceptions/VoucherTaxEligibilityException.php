<?php

namespace App\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class VoucherTaxEligibilityException extends HttpException implements ClientAware, ProvidesExtensions
{
    public function __construct(private readonly string $reason, string $message)
    {
        parent::__construct(409, $message);
    }

    public function isClientSafe(): bool
    {
        return true;
    }

    public function getExtensions(): array
    {
        return ['code' => 'VOUCHER_TAX_INELIGIBLE', 'status' => 409, 'reason' => $this->reason];
    }
}
