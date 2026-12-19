<?php

namespace App\GraphQL\Scalars;

use GraphQL\Error\Error;
use GraphQL\Language\AST\Node;
use GraphQL\Type\Definition\ScalarType;

final class RefundCancellationJSON extends ScalarType
{
    public function serialize($value): array
    {
        if (! is_array($value)) {
            throw new Error('Expected a refund cancellation object.');
        }

        return $value;
    }

    public function parseValue($value): never
    {
        throw new Error('Refund cancellation status is output-only.');
    }

    public function parseLiteral(Node $valueNode, ?array $variables = null): never
    {
        throw new Error('Refund cancellation status is output-only.');
    }
}
