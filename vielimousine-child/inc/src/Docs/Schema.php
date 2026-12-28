<?php
declare(strict_types=1);

namespace Vie\Docs;

/**
 * Dựng JSON Schema từ chính chuỗi rule của {@see \Vie\Support\Validator}, để tài liệu
 * không lệch với kiểm tra dữ liệu thật. Có thêm vài rule chỉ dùng trong tài liệu:
 * datetime, object, list:<kiểu|Entity>, ref:<Entity>.
 */
final class Schema
{
    private const SCALARS = ['string', 'int', 'float', 'bool', 'email', 'date', 'phone', 'datetime', 'object', 'array'];

    /**
     * Schema của body từ bộ rule phẳng (`a`, `a.b`, `a.*`, `a.*.b`).
     *
     * @param array<string,string> $rules
     */
    public static function fromRules(array $rules, mixed $example = null): array
    {
        $tree = [];
        foreach ($rules as $path => $rule) {
            $node = &$tree;
            foreach (explode('.', $path) as $segment) {
                $node = &$node['children'][$segment];
            }
            $node['rule'] = $rule;
            unset($node);
        }
        return self::object($tree['children'] ?? [], $example);
    }

    /** Schema của một trường đơn lẻ. */
    public static function field(string $name, string $rule, mixed $example = null, ?string $description = null): array
    {
        $schema = self::describe(self::fromRule($rule, $name), $name, $description);
        if ($example !== null) {
            $schema['example'] = $example;
        }
        return $schema;
    }

    /** Suy schema từ dữ liệu mẫu, dùng cho phản hồi không có entity riêng. */
    public static function infer(mixed $value, ?string $name = null): array
    {
        $schema = match (true) {
            is_bool($value)  => ['type' => 'boolean'],
            is_int($value)   => ['type' => 'integer'],
            is_float($value) => ['type' => 'number'],
            is_array($value) && array_is_list($value) => ['type' => 'array'] + ($value === [] ? [] : ['items' => self::infer($value[0])]),
            is_array($value), is_object($value) => [
                'type'       => 'object',
                'properties' => self::inferProperties((array) $value),
            ],
            $value === null  => ['type' => ['string', 'null']],
            default          => ['type' => 'string'],
        };
        return $name === null ? $schema : self::describe($schema, $name);
    }

    /** Cho phép null ở các trường mà dữ liệu mẫu không thể hiện được, ở mọi cấp. */
    public static function nullable(array $schema, string ...$fields): array
    {
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $property = self::nullable($property, ...$fields);
            if (in_array($name, $fields, true) && is_string($property['type'] ?? null)) {
                $property['type'] = [$property['type'], 'null'];
            }
            $schema['properties'][$name] = $property;
        }
        if (isset($schema['items'])) {
            $schema['items'] = self::nullable($schema['items'], ...$fields);
        }
        return $schema;
    }

    public static function ref(string $entity): array
    {
        return ['$ref' => '#/components/schemas/' . $entity];
    }

    private static function inferProperties(array $value): array|\stdClass
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::infer($item, (string) $key);
        }
        return $out === [] ? new \stdClass() : $out;
    }

    private static function object(array $children, mixed $example): array
    {
        $properties = [];
        $required   = [];
        foreach ($children as $name => $node) {
            $rule   = $node['rule'] ?? 'nullable|array';
            $value  = is_array($example) ? ($example[$name] ?? null) : null;
            $nested = $node['children'] ?? [];

            $schema = self::fromRule($rule, $name);
            if (isset($nested['*'])) {
                $item  = $nested['*'];
                $first = is_array($value) ? ($value[0] ?? null) : null;
                $schema['items'] = isset($item['children'])
                    ? self::object($item['children'], $first)
                    : self::fromRule($item['rule'], $name . '_item');
            } elseif ($nested !== []) {
                $isNull = is_array($schema['type'] ?? null);
                $schema = array_merge(self::object($nested, $value), $isNull ? ['type' => ['object', 'null']] : []);
            }

            $schema = self::describe($schema, $name);
            if ($value !== null) {
                $schema['example'] = $value;
            }
            $properties[$name] = $schema;
            if (in_array('required', explode('|', $rule), true)) {
                $required[] = $name;
            }
        }
        $out = ['type' => 'object', 'properties' => $properties];
        return $required === [] ? $out : $out + ['required' => $required];
    }

    private static function fromRule(string $rule, string $name): array
    {
        $rules    = explode('|', $rule);
        $nullable = in_array('nullable', $rules, true);
        $kind     = 'string';
        foreach ($rules as $r) {
            if (in_array($r, self::SCALARS, true)) {
                $kind = $r;
            }
        }

        $schema = match ($kind) {
            'int'      => ['type' => 'integer'],
            'float'    => ['type' => 'number'],
            'bool'     => ['type' => 'boolean'],
            'email'    => ['type' => 'string', 'format' => 'email'],
            'date'     => ['type' => 'string', 'format' => 'date'],
            'phone'    => ['type' => 'string', 'pattern' => '^[0-9+\-\s().]{7,20}$'],
            'datetime' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$'],
            'object', 'array' => Fields::shape($name) ?? ['type' => $kind],
            default    => ['type' => 'string'],
        };

        $notes = [];
        usort($rules, static fn(string $a, string $b): int => (int) str_starts_with($b, 'list:') <=> (int) str_starts_with($a, 'list:'));
        foreach ($rules as $r) {
            [$key, $param] = array_pad(explode(':', $r, 2), 2, '');
            switch ($key) {
                case 'min':
                    $schema[self::isText($schema) ? 'minLength' : 'minimum'] = (int) $param;
                    break;
                case 'max':
                    $schema[self::isText($schema) ? 'maxLength' : 'maximum'] = (int) $param;
                    break;
                case 'min_items':
                    $schema['minItems'] = (int) $param;
                    break;
                case 'max_items':
                    $schema['maxItems'] = (int) $param;
                    break;
                case 'in':
                    $schema['enum'] = explode(',', $param);
                    break;
                case 'exists':
                    $notes[] = 'Phải tồn tại trong hệ thống.';
                    break;
                case 'unique':
                    $notes[] = 'Không được trùng với bản ghi khác.';
                    break;
                case 'list':
                    $schema = [
                        'type'  => 'array',
                        'items' => in_array($param, self::SCALARS, true) ? self::fromRule($param, $name . '_item') : self::ref($param),
                    ];
                    break;
                case 'ref':
                    $schema = $nullable ? ['anyOf' => [self::ref($param), ['type' => 'null']]] : self::ref($param);
                    break;
            }
        }
        if ($nullable && isset($schema['type'])) {
            $schema['type'] = [...(array) $schema['type'], 'null'];
            if (isset($schema['enum'])) {
                $schema['enum'][] = null;
            }
        }
        if ($notes !== []) {
            $schema['description'] = implode(' ', $notes);
        }
        return $schema;
    }

    private static function describe(array $schema, string $name, ?string $override = null): array
    {
        $text = $override ?? Fields::description($name);
        if ($text === null) {
            return $schema;
        }
        $schema['description'] = trim($text . ' ' . ($schema['description'] ?? ''));
        return $schema;
    }

    private static function isText(array $schema): bool
    {
        return ($schema['type'] ?? '') === 'string';
    }
}
