<?php
declare(strict_types=1);

namespace Vie\Docs;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Repository\AbstractRepository;

/**
 * Sinh các thao tác chuẩn của một tài nguyên (danh sách, chi tiết, tạo, sửa, xóa).
 * Kết quả có khóa list/show/create/update/delete để nhóm bổ sung chi tiết riêng.
 */
final class Crud
{
    /**
     * @param string $one        tên số ít dùng trong operationId, ví dụ RoomPrice
     * @param string $many       tên số nhiều dùng trong operationId, ví dụ RoomPrices
     * @param string $label      tên tiếng Việt, viết thường
     * @param string $notFound   chủ ngữ trong thông báo 404 của controller
     */
    public function __construct(
        private readonly string $path,
        private readonly string $one,
        private readonly string $many,
        private readonly string $label,
        private readonly string $notFound,
        private readonly string $entity,
        private readonly AbstractRepository $repo,
        private readonly string $readCap,
        private readonly string $writeCap,
    ) {
    }

    /** @param array<string,string[]> $enums */
    public function list(array $enums = [], string $note = '', ?string $entity = null): Operation
    {
        return Operation::get($this->path, 'list' . $this->many, "Danh sách {$this->label}", trim("Lấy {$this->label} có phân trang, sắp xếp và bộ lọc. {$note}"))
            ->cap($this->readCap)
            ->listQuery($this->repo, $enums)
            ->page($entity ?? $this->entity, $this->repo);
    }

    public function show(string $note = '', ?string $entity = null): Operation
    {
        return $this->missing(Operation::get($this->path . '/{id}', 'get' . $this->one, "Chi tiết {$this->label}", trim("Lấy một {$this->label} theo ID. {$note}")))
            ->cap($this->readCap)
            ->entity($entity ?? $this->entity);
    }

    public function create(array $rules, array $example, string $note = '', ?array $invalid = null): Operation
    {
        [$field, $message] = $invalid ?? self::firstRequired($rules);
        return Operation::post($this->path, 'create' . $this->one, "Tạo {$this->label}", trim("Tạo mới một {$this->label}. {$note}"))
            ->cap($this->writeCap)
            ->body($rules, $example)
            ->entity($this->entity, 201)
            ->fails(422, 'validation_error', $message, $field);
    }

    public function update(array $rules, array $example, string $note = ''): Operation
    {
        $field = (string) array_key_first($example);
        return $this->missing(Operation::update($this->path . '/{id}', 'update' . $this->one, "Sửa {$this->label}", trim("Cập nhật một {$this->label}. Chỉ các trường được gửi mới thay đổi. {$note}")))
            ->cap($this->writeCap)
            ->body($rules, $example)
            ->data(EntityCatalog::exampleWith($this->entity, $example), 200, Schema::ref($this->entity))
            ->fails(422, 'validation_error', "{$field} không hợp lệ", $field);
    }

    public function delete(string $why, string $note = ''): Operation
    {
        return $this->missing(Operation::delete($this->path . '/{id}', 'delete' . $this->one, "Xóa {$this->label}", trim("Xóa một {$this->label} theo ID. {$note}")))
            ->cap($this->writeCap)
            ->danger($why);
    }

    private function missing(Operation $operation): Operation
    {
        return $operation
            ->pathParam('id', "ID {$this->label}.", (int) EntityCatalog::example($this->entity)['id'])
            ->fails(404, 'not_found', "{$this->notFound} không tồn tại");
    }

    /** @return array{string,string} */
    private static function firstRequired(array $rules): array
    {
        foreach ($rules as $field => $rule) {
            if (str_starts_with($rule, 'required')) {
                return [$field, "{$field} là bắt buộc"];
            }
        }
        return ['body', 'Dữ liệu không hợp lệ'];
    }
}
