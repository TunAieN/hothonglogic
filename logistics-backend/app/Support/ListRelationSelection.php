<?php

namespace App\Support;

use GraphQL\Type\Definition\ResolveInfo;

/** GraphQL field names (aliases/fragments included by ResolveInfo), never request strings. */
class ListRelationSelection
{
    public static function selected(?ResolveInfo $info): ?array
    {
        return $info ? ($info->getFieldSelection(12)['data'] ?? []) : null;
    }

    public static function relations(?ResolveInfo $info, array $map, array $fallback): array
    {
        $selected = self::selected($info);
        if ($selected === null) return $fallback;
        $relations = [];
        foreach ($map as $field => $paths) {
            if (array_key_exists($field, $selected)) array_push($relations, ...$paths);
        }

        return array_values(array_unique($relations));
    }
}
