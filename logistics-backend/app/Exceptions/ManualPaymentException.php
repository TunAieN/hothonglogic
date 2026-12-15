<?php

namespace App\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ManualPaymentException extends HttpException implements ClientAware, ProvidesExtensions
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($status, $message);
    }

    public function isClientSafe(): bool { return true; }

    public function getExtensions(): array
    {
        return ['code' => $this->status === 409 ? 'MANUAL_PAYMENT_CONFLICT' : 'MANUAL_PAYMENT_REJECTED', 'status' => $this->status];
    }
}
