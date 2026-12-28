<?php
declare(strict_types=1);

namespace Vie\Docs;

/** Sinh tham số truy vấn của API danh sách từ AbstractRepository::describeQuery(). */
final class ListQuery
{
    private const TYPES = ['int' => 'integer', 'float' => 'number', 'bool' => 'boolean'];

    /**
     * @param array{filters:array,sorts:string[],default_sort:array<string,string>,max_per_page:int} $query
     * @param array<string,string[]> $enums giá trị hợp lệ của từng bộ lọc
     */
    public static function parameters(array $query, array $enums, bool $selectable): array
    {
        $out = [
            self::param('page', 'Trang cần lấy, bắt đầu từ 1.', ['type' => 'integer', 'minimum' => 1, 'default' => 1], 1),
            self::param('per_page', 'Số bản ghi mỗi trang.', ['type' => 'integer', 'minimum' => 1, 'maximum' => $query['max_per_page'], 'default' => 20], 20),
        ];

        $sorts   = array_merge($query['sorts'], array_map(static fn(string $s): string => '-' . $s, $query['sorts']));
        $default = implode(', ', array_map(static fn(string $c, string $d): string => $c . ' ' . strtolower($d), array_keys($query['default_sort']), $query['default_sort']));
        $out[]   = self::param('sort', "Trường sắp xếp; thêm dấu trừ ở đầu để giảm dần. Mặc định: {$default}.", ['type' => 'string', 'enum' => $sorts]);
        $out[]   = self::param('order', 'Chiều sắp xếp, chỉ có tác dụng khi sort được gửi và không có dấu trừ.', ['type' => 'string', 'enum' => ['asc', 'desc']]);
        if ($selectable) {
            $out[] = self::param('fields', 'Chỉ lấy một số cột, ngăn cách bằng dấu phẩy.', ['type' => 'array', 'items' => ['type' => 'string']]) + ['style' => 'form', 'explode' => false];
        }

        foreach ($query['filters'] as $name => $filter) {
            $out[] = self::filter((string) $name, $filter, $enums[$name] ?? null);
        }
        return $out;
    }

    private static function filter(string $name, array $filter, ?array $enum): array
    {
        $column = (string) $filter['column'];
        $value  = ['type' => self::TYPES[$filter['cast']] ?? 'string'] + ($enum === null ? [] : ['enum' => $enum]);
        $label  = rtrim(Fields::filter($name) ?? Fields::description($column) ?? $column, '.');

        return match ($filter['type']) {
            'search'    => self::param('q', 'Từ khóa tìm kiếm.', ['type' => 'string']),
            'bool'      => self::param($name, "Lọc: {$label}.", ['type' => 'boolean']),
            'in'        => self::param($name, "Lọc: {$label}. Nhiều giá trị ngăn cách bằng dấu phẩy.", ['type' => 'array', 'items' => $value]) + ['style' => 'form', 'explode' => false],
            'range_min' => self::param($name, "Giá trị tối thiểu của {$column}.", $value),
            'range_max' => self::param($name, "Giá trị tối đa của {$column}.", $value),
            'date_from' => self::param($name, "Từ ngày (theo {$column}).", ['type' => 'string', 'format' => 'date']),
            'date_to'   => self::param($name, "Đến hết ngày (theo {$column}).", ['type' => 'string', 'format' => 'date']),
            default     => self::param($name, "Lọc: {$label}.", $value),
        };
    }

    private static function param(string $name, string $description, array $schema, mixed $example = null): array
    {
        $out = ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => $schema];
        return $example === null ? $out : $out + ['example' => $example];
    }
}
