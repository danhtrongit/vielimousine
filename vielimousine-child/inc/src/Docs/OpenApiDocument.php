<?php
declare(strict_types=1);

namespace Vie\Docs;

/** Ghép tài liệu OpenAPI 3.1 từ các file theo nhóm trong Docs/Paths. */
final class OpenApiDocument
{
    /** Thứ tự ở đây là thứ tự hiển thị nhóm. */
    private const GROUPS = [
        Paths\Access\AuthPaths::class,
        Paths\Access\ApiKeyPaths::class,
        Paths\Catalog\HotelPaths::class,
        Paths\Catalog\RoomPaths::class,
        Paths\Catalog\PricingPaths::class,
        Paths\Sales\OrderPaths::class,
        Paths\Sales\BookingQuotePaths::class,
        Paths\Sales\CustomerPaths::class,
        Paths\Sales\PaymentPaths::class,
        Paths\Sales\CouponPaths::class,
        Paths\Sales\ReportPaths::class,
        Paths\Catalog\MediaPaths::class,
        Paths\Site\PublicPaths::class,
        Paths\Site\WebhookPaths::class,
        Paths\Admin\UserPaths::class,
        Paths\Admin\SettingsPaths::class,
        Paths\Admin\BackupPaths::class,
        Paths\Admin\AuditPaths::class,
        Paths\Admin\SystemPaths::class,
    ];

    /** @return array<string,mixed> */
    public static function build(string $baseUrl): array
    {
        $tags  = [];
        $paths = [];
        foreach (self::GROUPS as $group) {
            [$slug, $name, $description] = $group::tag();
            $tags[] = ['name' => $slug, 'x-displayName' => $name, 'description' => $description];
            foreach ($group::operations() as $operation) {
                foreach ($operation->methods() as $method) {
                    $paths[$operation->path][strtolower($method)] = $operation->toArray($method, $slug);
                }
            }
        }

        return [
            'openapi' => '3.1.0',
            'info'    => [
                'title'              => 'Vielimousine API',
                'version'            => defined('VIE_CHILD_VERSION') ? (string) VIE_CHILD_VERSION : '1.0.0',
                'description'        => self::description(),
                'x-vie-rate-limits'  => RateLimits::all(),
            ],
            'servers'    => [['url' => $baseUrl, 'description' => 'Máy chủ hiện tại']],
            'tags'       => $tags,
            'paths'      => $paths,
            'components' => [
                'securitySchemes' => [
                    'ApiKeyAuth' => [
                        'type'        => 'apiKey',
                        'in'          => 'header',
                        'name'        => 'X-API-Key',
                        'description' => 'Khóa API cấp cho ứng dụng/hệ thống bên ngoài. Chỉ gọi được các API có x-vie-scope và khóa phải có đúng phạm vi đó.',
                    ],
                    'BearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'JWT',
                        'description'  => 'Access token lấy từ POST /auth/token, mang đúng quyền của tài khoản đăng nhập.',
                    ],
                ],
                'schemas' => Entities\EntityCatalog::schemas(),
            ],
        ];
    }

    private static function description(): string
    {
        return implode("\n\n", [
            'API cho ứng dụng/hệ thống bên ngoài và trang quản trị.',
            'Mọi phản hồi JSON có dạng {success, data, meta, errors}. Khi lỗi, success là false, data là null và errors chứa danh sách {code, field, message, meta?}. Ngoại lệ: webhook thanh toán, file PDF hoá đơn và tài liệu OpenAPI trả nội dung riêng; xóa thành công trả 204 không có nội dung.',
            'Gửi nội dung JSON kèm header Content-Type: application/json.',
            'Số tiền là số nguyên VND. Ngày có dạng YYYY-MM-DD, ngày giờ có dạng YYYY-MM-DD HH:MM:SS.',
            'API công khai không cần xác thực. Không gửi X-API-Key tới các API có x-vie-scope là null: hệ thống từ chối với mã api_key_route_not_allowed.',
        ]);
    }
}
