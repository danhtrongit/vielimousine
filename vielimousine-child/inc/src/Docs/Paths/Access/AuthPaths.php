<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Access;

use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Validation\Schemas\LoginValidation;

final class AuthPaths implements PathGroup
{
    private const REFRESH = '<REFRESH_TOKEN>';
    private const TOKEN_RULES = ['refresh_token' => 'required|string'];

    public static function tag(): array
    {
        return ['auth', 'Xác thực', 'Đổi tài khoản lấy access token, làm mới, thu hồi và xem thông tin tài khoản. Ứng dụng/hệ thống bên ngoài dùng các API /auth/token; các API /auth/login, /auth/refresh, /auth/logout dùng cookie và dành cho trang quản trị.'];
    }

    public static function operations(): array
    {
        $credentials = ['username' => 'nhanvien.mau', 'password' => '<MAT_KHAU>'];
        $tokenRules  = array_intersect_key(LoginValidation::rules(), $credentials);
        $pair        = [
            'access_token'       => '<ACCESS_TOKEN>',
            'refresh_token'      => self::REFRESH,
            'token_type'         => 'Bearer',
            'expires_in'         => 900,
            'refresh_expires_in' => 2592000,
            'user'               => EntityCatalog::example('Account'),
        ];
        $session = array_diff_key($pair, ['refresh_token' => 0, 'refresh_expires_in' => 0]);

        return [
            Operation::post('/auth/token', 'issueToken', 'Cấp access token', 'Đổi tên đăng nhập và mật khẩu lấy access token và refresh token. Không dùng cookie: ứng dụng tự lưu refresh token ở nơi an toàn. Token mang đúng quyền của tài khoản. Đăng nhập sai nhiều lần sẽ bị khóa tạm thời theo IP.')
                ->public()->limit('auth_login')
                ->body($tokenRules, $credentials)
                ->data($pair, 200, self::withAccount($pair))
                ->fails(401, 'invalid_credentials', 'Tài khoản hoặc mật khẩu không đúng')
                ->fails(422, 'validation_error', 'username là bắt buộc', 'username'),

            Operation::post('/auth/token/refresh', 'refreshToken', 'Làm mới access token', 'Đổi refresh token lấy cặp token mới. Refresh token cũ hết hiệu lực ngay; hãy lưu token mới trước khi gọi tiếp. Dùng lại token cũ sẽ khiến cả phiên bị thu hồi. Không gửi nhiều yêu cầu làm mới cùng lúc.')
                ->public()->limit('auth_refresh')
                ->body(self::TOKEN_RULES, ['refresh_token' => self::REFRESH])
                ->data($pair, 200, self::withAccount($pair))
                ->fails(401, 'invalid_token', 'Token không hợp lệ: not_found')
                ->fails(401, 'token_reuse_detected', 'Refresh token bị reuse — toàn bộ session đã bị thu hồi')
                ->fails(422, 'validation_error', 'refresh_token là bắt buộc', 'refresh_token'),

            Operation::post('/auth/token/revoke', 'revokeToken', 'Thu hồi refresh token', 'Kết thúc phiên của refresh token. Luôn trả thành công, kể cả khi token không còn hợp lệ.')
                ->public()->limit('auth_refresh')
                ->body(self::TOKEN_RULES, ['refresh_token' => self::REFRESH])
                ->data(['revoked' => true])
                ->fails(422, 'validation_error', 'refresh_token là bắt buộc', 'refresh_token'),

            Operation::get('/auth/me', 'getCurrentAccount', 'Tài khoản hiện tại', 'Thông tin và quyền của tài khoản đang dùng access token.')
                ->entity('Account'),

            Operation::post('/auth/login', 'login', 'Đăng nhập trang quản trị', 'Đăng nhập cho trang quản trị. Refresh token được đặt trong cookie HttpOnly, không có trong nội dung trả về.')
                ->public()->limit('auth_login')
                ->body(LoginValidation::rules(), $credentials + ['remember' => false])
                ->data($session, 200, self::withAccount($session))
                ->fails(401, 'invalid_credentials', 'Tài khoản hoặc mật khẩu không đúng')
                ->fails(422, 'validation_error', 'username là bắt buộc', 'username'),

            Operation::post('/auth/refresh', 'refreshSession', 'Làm mới phiên trang quản trị', 'Đọc refresh token từ cookie và cấp access token mới. Không cần nội dung gửi lên.')
                ->public()->limit('auth_refresh')
                ->data($session, 200, self::withAccount($session))
                ->fails(401, 'no_refresh', 'Thiếu refresh token')
                ->fails(401, 'token_reuse_detected', 'Refresh token bị reuse — toàn bộ session đã bị thu hồi')
                ->fails(401, 'invalid_token', 'Token không hợp lệ: not_found'),

            Operation::post('/auth/logout', 'logout', 'Đăng xuất trang quản trị', 'Thu hồi refresh token trong cookie và xóa cookie.')
                ->public()
                ->data(['logged_out' => true]),
        ];
    }

    private static function withAccount(array $example): array
    {
        $schema = Schema::infer($example);
        $schema['properties']['user'] = Schema::ref('Account');
        return $schema;
    }
}
