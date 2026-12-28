<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Admin;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Validation\Schemas\UserValidation;

final class UserPaths implements PathGroup
{
    private const CAP = 'vie_manage_users';

    public static function tag(): array
    {
        return ['users', 'Tài khoản', 'Tài khoản nhân viên. Không cấp được cho khóa API.'];
    }

    public static function operations(): array
    {
        $one = static fn(Operation $op): Operation => $op->cap(self::CAP)->pathParam('id', 'ID tài khoản.', 5)->fails(404, 'not_found', 'Người dùng không tồn tại');
        return [
            Operation::get('/users', 'listUsers', 'Danh sách nhân viên', 'Toàn bộ tài khoản có quyền dùng trang quản trị, không phân trang.')
                ->cap('vie_view_reports')
                ->data([EntityCatalog::example('StaffMember')], 200, ['type' => 'array', 'items' => Schema::ref('StaffMember')]),
            $one(Operation::get('/users/{id}', 'getUser', 'Chi tiết tài khoản', 'Lấy một tài khoản theo ID.'))->entity('User'),
            Operation::post('/users', 'createUser', 'Tạo tài khoản', 'Tạo tài khoản kinh doanh hoặc quản lý khách sạn. Không tạo được quản trị viên.')
                ->cap(self::CAP)
                ->body(UserValidation::createRules(), ['user_login' => 'nhanvien.mau', 'email' => 'nhanvien@example.com', 'password' => '<MAT_KHAU>', 'display_name' => 'Nhân viên Mẫu', 'role' => 'vie_sales'])
                ->entity('User', 201)
                ->danger('Tài khoản mới đăng nhập được ngay.')
                ->fails(422, 'validation_error', 'Tên đăng nhập đã tồn tại', 'user_login'),
            $one(Operation::update('/users/{id}', 'updateUser', 'Sửa tài khoản', 'Chỉ các trường được gửi mới thay đổi.'))
                ->body(UserValidation::updateRules(), ['display_name' => 'Nhân viên Mẫu'])
                ->entity('User')
                ->danger('Đổi mật khẩu hoặc vai trò có hiệu lực ngay với người dùng.')
                ->fails(403, 'forbidden', 'Không thể chỉnh sửa tài khoản quản trị viên')
                ->fails(422, 'validation_error', 'Email đã tồn tại', 'email'),
            $one(Operation::delete('/users/{id}', 'deleteUser', 'Xóa tài khoản', 'Xóa một tài khoản nhân viên.'))
                ->danger('Xóa hẳn tài khoản, không thể hoàn tác.')
                ->fails(403, 'forbidden', 'Không thể xóa tài khoản quản trị viên')
                ->fails(500, 'delete_failed', 'Không thể xóa người dùng'),
        ];
    }
}
