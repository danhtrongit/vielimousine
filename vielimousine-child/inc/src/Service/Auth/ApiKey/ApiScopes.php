<?php
declare(strict_types=1);

namespace Vie\Service\Auth\ApiKey;

/**
 * Phạm vi (scope) của khóa API và bảng ánh xạ route → scope.
 *
 * Mặc định từ chối: route không có trong {@see self::ROUTES} thì khóa API không gọi được.
 * Cố ý KHÔNG ánh xạ: users, settings, backup, api-keys, docs, auth, tokens, activity-log
 * (nhật ký chứa cả giá vốn và thao tác quản trị) và các route công khai (không cần khóa).
 */
final class ApiScopes
{
    /** Pattern đăng ký trong RestRouter (bỏ namespace) => resource. */
    public const ROUTES = [
        '/hotels'                  => 'hotels',
        '/hotels/(?P<id>\d+)'      => 'hotels',
        '/rooms'                   => 'rooms',
        '/rooms/(?P<id>\d+)'       => 'rooms',

        '/room-prices'                  => 'pricing',
        '/room-prices/(?P<id>\d+)'      => 'pricing',
        '/room-prices/bulk'             => 'pricing',
        '/surcharges'                   => 'pricing',
        '/surcharges/(?P<id>\d+)'       => 'pricing',
        '/surcharge-prices'             => 'pricing',
        '/surcharge-prices/(?P<id>\d+)' => 'pricing',
        '/surcharge-prices/bulk'        => 'pricing',
        '/ticket-prices'                => 'pricing',
        '/ticket-prices/(?P<id>\d+)'    => 'pricing',
        '/ticket-prices/bulk'           => 'pricing',
        '/pricing/matrix'               => 'pricing',
        '/pricing/cells'                => 'pricing',

        '/orders'                                => 'orders',
        '/orders/(?P<id>\d+)'                    => 'orders',
        '/orders/draft'                          => 'orders',
        '/orders/draft/(?P<id>\d+)'              => 'orders',
        '/orders/(?P<id>\d+)/cancel'             => 'orders',
        '/orders/(?P<id>\d+)/transition'         => 'orders',
        '/orders/(?P<id>\d+)/send-checkin-code'  => 'orders',
        '/orders/(?P<id>\d+)/invoice'            => 'orders',
        '/orders/(?P<id>\d+)/invoice/data'       => 'orders',
        '/order-items'                           => 'orders',
        '/order-items/(?P<id>\d+)'               => 'orders',

        '/booking-quotes'                                    => 'booking-quotes',
        '/booking-quotes/(?P<id>\d+)'                        => 'booking-quotes',
        '/booking-quotes/(?P<id>\d+)/publish'                => 'booking-quotes',
        '/booking-quotes/(?P<id>\d+)/revoke'                 => 'booking-quotes',
        '/booking-quotes/(?P<id>\d+)/duplicate'              => 'booking-quotes',
        '/booking-quotes/(?P<id>\d+)/payment-review/resolve' => 'booking-quotes',
        '/booking-quotes/(?P<id>\d+)/order-draft'            => 'booking-quotes',

        '/customers'               => 'customers',
        '/customers/(?P<id>\d+)'   => 'customers',
        '/payments'                => 'payments',
        '/payments/(?P<id>\d+)'    => 'payments',
        '/coupons'                 => 'coupons',
        '/coupons/(?P<id>\d+)'     => 'coupons',
        '/coupons/bulk-generate'   => 'coupons',
        '/coupon-usage'            => 'coupons',
        '/reports/by-hotel'        => 'reports',
        '/reports/orders-export'   => 'reports',
        '/media'                   => 'media',
        '/media/(?P<id>\d+)'       => 'media',
    ];

    /**
     * scope => [nhãn, mô tả, nhạy cảm, quyền WordPress được phép dùng].
     * Quyền ở đây chỉ là trần: người tạo khóa vẫn phải thật sự có quyền đó.
     */
    private const DEFINITIONS = [
        'hotels:read'  => ['Xem khách sạn', 'Danh sách và chi tiết khách sạn.', false, ['vie_manage_inventory']],
        'hotels:write' => ['Quản lý khách sạn', 'Tạo, sửa, xóa khách sạn. Đổi giá vé mặc định cần thêm phạm vi ghi bảng giá.', false, ['vie_manage_inventory']],
        'rooms:read'   => ['Xem loại phòng', 'Danh sách và chi tiết loại phòng.', false, ['vie_manage_inventory']],
        'rooms:write'  => ['Quản lý loại phòng', 'Tạo, sửa, xóa loại phòng. Đổi giá cơ bản cần thêm phạm vi ghi bảng giá.', false, ['vie_manage_inventory']],

        'pricing:read'  => ['Xem bảng giá', 'Giá phòng, phụ thu, giá vé. Mở khóa các trường giá vốn và lợi nhuận trong đơn hàng, báo cáo.', true, ['vie_manage_pricing']],
        'pricing:write' => ['Quản lý bảng giá', 'Sửa giá phòng, phụ thu, giá vé, kể cả hàng loạt. Mở khóa các trường giá vốn và lợi nhuận.', true, ['vie_manage_pricing']],

        'orders:read'  => ['Xem đơn hàng', 'Mọi đơn hàng, đơn nháp, dòng đơn và hoá đơn. Có thông tin cá nhân của khách.', true, ['vie_view_own_orders', 'vie_view_all_orders', 'vie_create_orders', 'vie_print_order']],
        'orders:write' => ['Quản lý đơn hàng', 'Tạo, sửa, huỷ, chuyển trạng thái đơn và gửi mã nhận phòng. Có thông tin cá nhân của khách.', true, ['vie_view_own_orders', 'vie_view_all_orders', 'vie_create_orders', 'vie_cancel_orders', 'vie_manage_orders']],

        'booking-quotes:read'  => ['Xem báo giá', 'Mọi báo giá và lịch sử thanh toán của báo giá. Có thông tin cá nhân của khách.', true, ['vie_view_own_booking_quotes', 'vie_view_all_booking_quotes']],
        'booking-quotes:write' => ['Quản lý báo giá', 'Tạo, sửa, phát hành, thu hồi báo giá và tạo đơn nháp từ báo giá. Có thông tin cá nhân của khách.', true, ['vie_view_own_booking_quotes', 'vie_view_all_booking_quotes', 'vie_create_booking_quotes', 'vie_create_orders']],

        'customers:read'  => ['Xem khách hàng', 'Danh sách và chi tiết khách hàng, gồm số điện thoại và email.', true, ['vie_manage_customers']],
        'customers:write' => ['Quản lý khách hàng', 'Tạo, sửa, xóa khách hàng.', true, ['vie_manage_customers']],
        'payments:read'   => ['Xem thanh toán', 'Nhật ký thanh toán của mọi đơn hàng.', true, ['vie_view_all_orders']],
        'payments:write'  => ['Ghi thanh toán', 'Ghi nhận thanh toán và hoàn tiền cho đơn hàng.', true, ['vie_view_all_orders', 'vie_manage_payments']],
        'coupons:read'    => ['Xem mã giảm giá', 'Mã giảm giá và lịch sử sử dụng.', false, ['vie_manage_coupons']],
        'coupons:write'   => ['Quản lý mã giảm giá', 'Tạo, sửa, xóa mã giảm giá, kể cả hàng loạt.', false, ['vie_manage_coupons']],
        'reports:read'    => ['Xem báo cáo', 'Doanh thu theo khách sạn và dữ liệu chi tiết đơn hàng. Có thông tin cá nhân của khách.', true, ['vie_view_reports', 'vie_view_all_orders']],
        'media:read'      => ['Xem thư viện ảnh', 'Danh sách và chi tiết ảnh.', false, ['vie_manage_media']],
        'media:write'     => ['Quản lý thư viện ảnh', 'Tải lên, sửa thông tin và xóa ảnh.', false, ['vie_manage_media']],
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    /** @return array<int,array{key:string,resource:string,access:string,label:string,description:string,sensitive:bool}> */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $key => [$label, $description, $sensitive]) {
            [$resource, $access] = explode(':', $key);
            $out[] = compact('key', 'resource', 'access', 'label', 'description', 'sensitive');
        }
        return $out;
    }

    /**
     * @param string[] $scopes
     * @return string[]
     */
    public static function capabilities(array $scopes): array
    {
        $caps = [];
        foreach ($scopes as $scope) {
            array_push($caps, ...(self::DEFINITIONS[$scope][3] ?? []));
        }
        return array_values(array_unique($caps));
    }

    /** Scope cần có cho một route đã đăng ký, hoặc null nếu khóa API không được phép. */
    public static function forPattern(string $method, string $pattern): ?string
    {
        $resource = self::ROUTES[$pattern] ?? null;
        if ($resource === null) {
            return null;
        }
        $scope = $resource . ':' . (in_array(strtoupper($method), ['GET', 'HEAD'], true) ? 'read' : 'write');
        return isset(self::DEFINITIONS[$scope]) ? $scope : null;
    }

    /** Như {@see self::forPattern()} nhưng nhận đường dẫn thật; khớp giống hệt cách WordPress khớp route. */
    public static function forPath(string $method, string $path): ?string
    {
        foreach (array_keys(self::ROUTES) as $pattern) {
            if (preg_match('@^/' . VIE_API_NAMESPACE . $pattern . '$@i', $path) === 1) {
                return self::forPattern($method, $pattern);
            }
        }
        return null;
    }
}
