<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Access;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Service\Auth\RoleInstaller;
use Vie\Validation\Schemas\ApiKeyValidation;

final class ApiKeyPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['api-keys', 'Khóa API', 'Tạo, xem và thu hồi khóa API cho ứng dụng/hệ thống bên ngoài. Chỉ gọi được bằng access token của quản trị viên, không gọi được bằng khóa API.'];
    }

    public static function operations(): array
    {
        $cap = RoleInstaller::CAP_MANAGE_API;
        return [
            Operation::get('/api-keys', 'listApiKeys', 'Danh sách khóa API', 'Toàn bộ khóa API, mới nhất trước. Không trả khóa đầy đủ hoặc mã băm.')
                ->cap($cap)
                ->data([EntityCatalog::example('ApiKey')], 200, ['type' => 'array', 'items' => Schema::ref('ApiKey')]),

            Operation::post('/api-keys', 'createApiKey', 'Tạo khóa API', 'Tạo khóa với các phạm vi đã chọn. Khóa đầy đủ chỉ xuất hiện một lần trong phản hồi này; hệ thống chỉ lưu mã băm. Phạm vi ghi không tự kèm phạm vi đọc.')
                ->cap($cap)
                ->body(ApiKeyValidation::createRules(), ['name' => 'Hệ thống đối soát', 'scopes' => ['orders:read', 'payments:read'], 'expires_at' => '2027-12-31'])
                ->entity('ApiKeyCreated', 201)
                ->fails(422, 'validation_error', 'name là bắt buộc', 'name')
                ->danger('Ai có khóa này đều gọi được API trong phạm vi đã cấp. Chỉ cấp phạm vi cần thiết và lưu khóa ở nơi an toàn.'),

            Operation::get('/api-keys/scopes', 'listApiKeyScopes', 'Các phạm vi có thể cấp', 'Danh mục phạm vi kèm tên và mô tả, dùng khi tạo khóa.')
                ->cap($cap)
                ->data([EntityCatalog::example('ApiScope')], 200, ['type' => 'array', 'items' => Schema::ref('ApiScope')]),

            Operation::post('/api-keys/{id}/revoke', 'revokeApiKey', 'Thu hồi khóa API', 'Khóa ngừng hoạt động ngay. Gọi lại nhiều lần không thay đổi kết quả.')
                ->cap($cap)
                ->pathParam('id', 'ID khóa API.', 3)
                ->fails(404, 'not_found', 'Khóa API không tồn tại')
                ->data(EntityCatalog::exampleWith('ApiKey', ['status' => 'revoked', 'revoked_at' => '2027-03-02 08:00:00']), 200, Schema::ref('ApiKey'))
                ->danger('Không thể khôi phục khóa đã thu hồi. Ứng dụng đang dùng khóa sẽ mất kết nối ngay.'),
        ];
    }
}
