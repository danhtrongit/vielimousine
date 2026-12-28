<?php
declare(strict_types=1);

namespace Vie\Docs\Entities;

use Vie\Docs\Envelope;
use Vie\Docs\Schema;

/** Các schema dùng lại trong components/schemas, kèm dữ liệu mẫu (toàn bộ là dữ liệu giả). */
final class EntityCatalog
{
    /** @return array<string,array{string,array<string,array>}> */
    private static function all(): array
    {
        static $all = null;
        return $all ??= CatalogEntities::all() + OrderEntities::all() + QuoteEntities::all() + SystemEntities::all();
    }

    public static function schemas(): array
    {
        $out = ['ErrorResponse' => Envelope::errorSchema()];
        foreach (self::all() as $name => [$description, $fields]) {
            $properties = [];
            foreach ($fields as $field => $spec) {
                $properties[$field] = Schema::field($field, $spec[0], self::isReference($spec[0]) ? null : $spec[1], $spec[2] ?? null);
            }
            $out[$name] = ['type' => 'object', 'description' => $description, 'properties' => $properties];
        }
        return $out;
    }

    public static function example(string $entity): array
    {
        return array_map(static fn(array $spec): mixed => $spec[1], self::all()[$entity][1]);
    }

    /** Bộ mẫu bỏ bớt hoặc thay vài trường. */
    public static function exampleWith(string $entity, array $changes): array
    {
        return array_merge(self::example($entity), $changes);
    }

    private static function isReference(string $rule): bool
    {
        return preg_match('/(ref|list):[A-Z]/', $rule) === 1;
    }
}
