<?php

namespace App\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Only messages explicitly classified by the Staff adapter reach GraphQL. */
final class StaffOrderException extends HttpException implements ClientAware, ProvidesExtensions
{
    public function __construct(string $message, int $status, private readonly string $errorCode, private readonly ?string $reference = null, private readonly array $validation = [])
    {
        parent::__construct($status, $message);
    }

    public function isClientSafe(): bool { return true; }

    public function getExtensions(): array
    {
        return array_filter(['code'=>$this->errorCode, 'status'=>$this->getStatusCode(), 'reference'=>$this->reference, 'validation'=>$this->validation], fn ($value) => $value !== null && $value !== []);
    }
}
