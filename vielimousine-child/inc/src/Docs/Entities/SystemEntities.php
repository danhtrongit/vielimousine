<?php
declare(strict_types=1);

namespace Vie\Docs\Entities;

use Vie\Service\Auth\ApiKey\ApiScopes;

/** Tài khoản, phiên đăng nhập, khóa API, nhật ký. Mỗi trường: [rule, ví dụ, mô tả riêng?]. */
final class SystemEntities
{
    public static function all(): array
    {
        return [
            'Account' => ['Tài khoản đang đăng nhập.', self::account()],
            'User'    => ['Tài khoản nhân viên.', [
                'id'           => ['int', 5],
                'user_login'   => ['string', 'nhanvien.mau'],
                'email'        => ['string', 'nhanvien@example.com'],
                'display_name' => ['string', 'Nhân viên Mẫu'],
                'role'         => ['string', 'vie_sales'],
                'created'      => ['datetime', '2027-01-02 03:00:00', 'Thời điểm tạo (giờ UTC).'],
            ]],
            'StaffMember' => ['Nhân viên trong danh sách chọn.', [
                'id'           => ['int', 5],
                'display_name' => ['string', 'Nhân viên Mẫu'],
                'email'        => ['string', 'nhanvien@example.com'],
                'roles'        => ['array', ['vie_sales']],
            ]],
            'ApiKey' => ['Khóa API. Không bao giờ có khóa đầy đủ hoặc mã băm.', self::apiKey()],
            'ApiKeyCreated' => ['Khóa API vừa tạo.', self::apiKey() + [
                'key' => ['string', 'vie_<khoa_day_du_chi_hien_mot_lan>', 'Khóa đầy đủ, chỉ trả về một lần duy nhất.'],
            ]],
            'ApiScope' => ['Phạm vi có thể cấp cho khóa API.', [
                'key'         => ['string|in:' . implode(',', ApiScopes::keys()), 'orders:read', 'Mã phạm vi.'],
                'resource'    => ['string', 'orders'],
                'access'      => ['string|in:read,write', 'read'],
                'label'       => ['string', 'Xem đơn hàng'],
                'description' => ['string', 'Mọi đơn hàng, đơn nháp, dòng đơn và hoá đơn. Có thông tin cá nhân của khách.'],
                'sensitive'   => ['bool', true],
            ]],
            'Session' => ['Phiên đăng nhập (refresh token).', [
                'id'         => ['int', 700],
                'user_id'    => ['int', 5],
                'hash'       => ['string', str_repeat('0', 64)],
                'family'     => ['string', '8b3bb176-74db-427e-9427-24bda16aab4a'],
                'ip'         => ['nullable|string', '192.0.2.10'],
                'ua'         => ['nullable|string', 'ExampleClient/1.0'],
                'expires_at' => ['datetime', '2027-03-31 02:30:00', 'Thời điểm hết hạn (giờ UTC).'],
                'revoked_at' => ['nullable|datetime', null],
                'created_at' => ['datetime', '2027-03-01 02:30:00', 'Thời điểm tạo (giờ UTC).'],
            ]],
            'ActivityLog' => ['Một dòng nhật ký hoạt động.', [
                'id'            => ['int', 9100],
                'actor_user_id' => ['int', 1],
                'entity_type'   => ['string', 'order'],
                'entity_id'     => ['int', 1024],
                'action'        => ['string', 'update', 'Hành động đã thực hiện.'],
                'before_json'   => ['nullable|array', ['status' => 'pending']],
                'after_json'    => ['nullable|array', ['status' => 'confirmed']],
                'ip'            => ['nullable|string', '192.0.2.10'],
                'user_agent'    => ['nullable|string', 'ExampleClient/1.0'],
                'created_at'    => ['datetime', '2027-03-01 09:30:00'],
            ]],
        ];
    }

    private static function account(): array
    {
        return [
            'id'             => ['int', 5],
            'username'       => ['string', 'nhanvien.mau'],
            'display_name'   => ['string', 'Nhân viên Mẫu'],
            'email'          => ['string', 'nhanvien@example.com'],
            'roles'          => ['array', ['vie_sales']],
            'caps'           => ['array', ['vie_view_own_orders', 'vie_create_orders']],
            'managed_hotels' => ['list:int', []],
        ];
    }

    private static function apiKey(): array
    {
        return [
            'id'           => ['int', 3],
            'name'         => ['string', 'Hệ thống đối soát', 'Tên gợi nhớ.'],
            'prefix'       => ['string', 'vie_1a2b3c4d', 'Phần đầu của khóa, dùng để nhận biết.'],
            'scopes'       => ['array', ['orders:read', 'payments:read']],
            'status'       => ['string|in:active,expired,revoked', 'active', 'Trạng thái: active (đang dùng), expired (hết hạn), revoked (đã thu hồi).'],
            'expires_at'   => ['nullable|date', '2027-12-31', 'Ngày hết hạn (dùng được hết ngày này), null là không hết hạn.'],
            'last_used_at' => ['nullable|datetime', null],
            'last_used_ip' => ['nullable|string', null],
            'created_at'   => ['datetime', '2027-03-01 09:30:00'],
            'created_by'   => ['nullable|object', ['id' => 1, 'display_name' => 'Quản trị viên'], 'Người tạo khóa.'],
            'revoked_at'   => ['nullable|datetime', null],
        ];
    }
}
