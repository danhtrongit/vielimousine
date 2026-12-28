<?php
declare(strict_types=1);

namespace Vie\Docs;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Repository\AbstractRepository;
use Vie\Service\Auth\ApiKey\ApiScopes;

/** Mô tả một API; {@see self::toArray()} chuyển thành Operation Object của OpenAPI. */
final class Operation
{
    private const PATTERNS = [
        'id'        => '(?P<id>\d+)',
        'public_id' => '(?P<public_id>[a-f0-9]{32})',
    ];

    private const GENERIC_NOT_FOUND = 'Tài nguyên không tồn tại';

    private string $auth = 'user';
    /** @var string|string[]|null */
    private string|array|null $capability = null;
    private bool $danger = false;
    private ?string $bucket = null;
    private array $parameters = [];
    private ?array $body = null;
    private int $successStatus = 200;
    private array $success = ['description' => 'Thành công'];
    /** @var array<int,array<string,array>> */
    private array $errors = [];

    /** @param string[] $methods */
    private function __construct(
        private readonly array $methods,
        public readonly string $path,
        private readonly string $id,
        private readonly string $summary,
        private string $description,
    ) {
    }

    public static function get(string $path, string $id, string $summary, string $description): self
    {
        return new self(['GET'], $path, $id, $summary, $description);
    }

    public static function post(string $path, string $id, string $summary, string $description): self
    {
        return new self(['POST'], $path, $id, $summary, $description);
    }

    public static function put(string $path, string $id, string $summary, string $description): self
    {
        return new self(['PUT'], $path, $id, $summary, $description);
    }

    /** PUT và PATCH dùng chung một handler: chỉ các trường được gửi mới thay đổi. */
    public static function update(string $path, string $id, string $summary, string $description): self
    {
        return new self(['PUT', 'PATCH'], $path, $id, $summary, $description);
    }

    public static function delete(string $path, string $id, string $summary, string $description): self
    {
        $op = new self(['DELETE'], $path, $id, $summary, $description);
        $op->successStatus = 204;
        $op->success = ['description' => 'Đã xóa, không có nội dung trả về'];
        return $op;
    }

    public function public(): self
    {
        $this->auth = 'public';
        return $this;
    }

    public function signature(): self
    {
        $this->auth = 'signature';
        return $this;
    }

    /** Có nhiều quyền nghĩa là chỉ cần một trong số đó. */
    public function cap(string ...$caps): self
    {
        $this->capability = count($caps) === 1 ? $caps[0] : $caps;
        return $this;
    }

    public function danger(string $why): self
    {
        $this->danger = true;
        $this->description .= "\n\n**Lưu ý:** " . $why;
        return $this;
    }

    public function limit(string $bucket): self
    {
        $this->bucket = $bucket;
        return $this;
    }

    public function pathParam(string $name, string $description, int|string $example): self
    {
        $this->parameters[] = [
            'name'        => $name,
            'in'          => 'path',
            'required'    => true,
            'description' => $description,
            'schema'      => is_int($example) ? ['type' => 'integer', 'minimum' => 1] : ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$'],
            'example'     => $example,
        ];
        return is_int($example) ? $this->fails(404, 'not_found', self::GENERIC_NOT_FOUND) : $this;
    }

    public function query(string $name, string $rule, string $description, mixed $example = null, mixed $default = null): self
    {
        return $this->param('query', $name, $rule, $description, $example, $default);
    }

    /** Tham số nhận danh sách ngăn cách bằng dấu phẩy. */
    public function csvQuery(string $name, string $type, string $description, array $example): self
    {
        $this->parameters[] = [
            'name'        => $name,
            'in'          => 'query',
            'required'    => false,
            'description' => $description . ' Nhiều giá trị ngăn cách bằng dấu phẩy.',
            'style'       => 'form',
            'explode'     => false,
            'schema'      => ['type' => 'array', 'items' => ['type' => $type]],
            'example'     => $example,
        ];
        return $this;
    }

    public function header(string $name, string $rule, string $description, mixed $example = null): self
    {
        return $this->param('header', $name, $rule, $description, $example, null);
    }

    /** Thêm tham số danh sách: phân trang, sắp xếp và bộ lọc đúng như repository nhận. */
    public function listQuery(AbstractRepository $repo, array $enums = [], bool $selectable = true): self
    {
        $query = $repo->describeQuery();
        // has_vat đang so sánh mã số thuế với 0/1 nên không lọc được gì; chưa công bố cho tới khi sửa.
        unset($query['filters']['has_vat']);
        array_push($this->parameters, ...ListQuery::parameters($query, $enums, $selectable));
        return $this;
    }

    /** @param array<string,string> $rules */
    public function body(array $rules, array $example, bool $required = true): self
    {
        $this->body = [
            'required' => $required,
            'content'  => ['application/json' => [
                'schema'  => Schema::fromRules($rules, $example),
                'example' => $example === [] ? new \stdClass() : $example,
            ]],
        ];
        return $this;
    }

    public function upload(string $field, string $description): self
    {
        $this->body = [
            'required' => true,
            'content'  => ['multipart/form-data' => ['schema' => [
                'type'       => 'object',
                'properties' => [$field => ['type' => 'string', 'format' => 'binary', 'description' => $description]],
                'required'   => [$field],
            ]]],
        ];
        return $this;
    }

    public function entity(string $entity, int $status = 200): self
    {
        return $this->success($status, Schema::ref($entity), EntityCatalog::example($entity));
    }

    /** @param array<string,mixed>|null $extraMeta */
    public function page(string $entity, ?AbstractRepository $repo = null, bool $withSorts = true): self
    {
        $meta = ['pagination' => ['page' => 1, 'per_page' => 20, 'total' => 1, 'total_pages' => 1, 'has_next' => false, 'has_prev' => false]];
        if ($repo !== null) {
            $query = $repo->describeQuery();
            $field = (string) array_key_first($query['default_sort']);
            $meta += ['sort' => ['field' => $field, 'order' => strtolower($query['default_sort'][$field])], 'filters_applied' => []];
            if ($withSorts) {
                $meta['available_sorts'] = $query['sorts'];
            }
        }
        return $this->success(200, ['type' => 'array', 'items' => Schema::ref($entity)], [EntityCatalog::example($entity)], $meta);
    }

    /** Phản hồi không có entity riêng: schema suy từ mẫu, hoặc truyền vào khi mẫu chưa nói hết. */
    public function data(mixed $example, int $status = 200, ?array $schema = null): self
    {
        return $this->success($status, $schema ?? Schema::infer($example), $example);
    }

    public function binary(string $mime, string $description): self
    {
        $this->success = [
            'description' => $description,
            'content'     => [$mime => ['schema' => ['type' => 'string', 'format' => 'binary']]],
        ];
        return $this;
    }

    /** Phản hồi JSON không bọc envelope. */
    public function raw(string $description, array $schema, array $example): self
    {
        $this->success = [
            'description' => $description,
            'content'     => ['application/json' => ['schema' => $schema, 'example' => $example]],
        ];
        return $this;
    }

    public function fails(int $status, string $code, string $message, ?string $field = null, ?array $meta = null): self
    {
        if ($status === 404 && ($this->errors[404]['not_found']['summary'] ?? '') === self::GENERIC_NOT_FOUND) {
            unset($this->errors[404]);
        }
        $key  = $code . ($field !== null ? '_' . str_replace('.', '_', $field) : '');
        $same = $this->errors[$status][$key]['summary'] ?? $message;
        $key .= $same === $message ? '' : '_' . (count($this->errors[$status]) + 1);
        $this->errors[$status][$key] = [
            'summary' => $message,
            'value'   => Envelope::error($code, $message, $field, $meta),
        ];
        return $this;
    }

    public function failsRaw(int $status, string $description, array $example): self
    {
        $this->errors[$status]['error'] = ['summary' => $description, 'value' => $example];
        return $this;
    }

    /** @return string[] */
    public function methods(): array
    {
        return $this->methods;
    }

    /** Pattern đăng ký với WordPress, ví dụ /orders/(?P<id>\d+). */
    public function pattern(): string
    {
        return preg_replace_callback('/\{(\w+)\}/', static fn(array $m): string => self::PATTERNS[$m[1]], $this->path);
    }

    /** @return array<string,mixed> */
    public function toArray(string $method, string $tag): array
    {
        $scope = $this->auth === 'user' ? ApiScopes::forPattern($method, $this->pattern()) : null;
        $out   = [
            'operationId' => $this->id . ($method === 'PATCH' ? 'Partial' : ''),
            'tags'        => [$tag],
            'summary'     => $this->summary . ($method === 'PATCH' ? ' (PATCH)' : ''),
            'description' => $this->description . ($method === 'PATCH' ? "\n\nHoạt động giống hệt PUT: chỉ các trường được gửi mới thay đổi." : ''),
            'security'    => match (true) {
                $this->auth !== 'user' => [],
                $scope !== null        => [['ApiKeyAuth' => []], ['BearerAuth' => []]],
                default                => [['BearerAuth' => []]],
            },
        ];
        if ($this->parameters !== []) {
            $out['parameters'] = $this->parameters;
        }
        if ($this->body !== null) {
            $out['requestBody'] = $this->body;
        }
        $out['responses']        = $this->responses($scope);
        $out['x-vie-auth']       = $this->auth;
        $out['x-vie-capability'] = $this->capability;
        $out['x-vie-scope']      = $scope;
        $out['x-vie-danger']     = $this->danger;
        if ($this->bucket !== null) {
            $out['x-vie-rate-limit'] = RateLimits::get($this->bucket);
        }
        return $out;
    }

    private function responses(?string $scope): array
    {
        $errors = $this->errors;
        if ($this->auth === 'user') {
            $errors[401] = Envelope::unauthorized($scope !== null) + ($errors[401] ?? []);
            $forbidden   = Envelope::forbidden($this->capability !== null, $scope);
            if ($forbidden !== []) {
                $errors[403] = $forbidden + ($errors[403] ?? []);
            }
        }
        if ($this->bucket !== null || $scope !== null) {
            $errors[429] = Envelope::rateLimited() + ($errors[429] ?? []);
        }
        ksort($errors);

        $out = [(string) $this->successStatus => $this->success];
        foreach ($errors as $status => $examples) {
            $out[(string) $status] = [
                'description' => Envelope::STATUS_TEXT[$status],
                'content'     => ['application/json' => [
                    'schema'   => isset(reset($examples)['value']['errors']) ? Schema::ref('ErrorResponse') : Schema::infer(reset($examples)['value']),
                    'examples' => $examples,
                ]],
            ];
            if ($status === 429) {
                $out['429']['headers'] = Envelope::rateHeaders();
            }
        }
        return $out;
    }

    private function success(int $status, array $schema, mixed $example, array $meta = []): self
    {
        $this->successStatus = $status;
        $this->success = [
            'description' => $status === 201 ? 'Đã tạo' : 'Thành công',
            'content'     => ['application/json' => [
                'schema'  => Envelope::schema($schema, $meta),
                'example' => Envelope::success($example, $meta),
            ]],
        ];
        return $this;
    }

    private function param(string $in, string $name, string $rule, string $description, mixed $example, mixed $default): self
    {
        $schema = Schema::field($name, $rule, null, $description);
        unset($schema['description']);
        if ($default !== null) {
            $schema['default'] = $default;
        }
        $param = [
            'name'        => $name,
            'in'          => $in,
            'required'    => in_array('required', explode('|', $rule), true),
            'description' => $description,
            'schema'      => $schema,
        ];
        if ($example !== null) {
            $param['example'] = $example;
        }
        $this->parameters[] = $param;
        return $this;
    }
}
