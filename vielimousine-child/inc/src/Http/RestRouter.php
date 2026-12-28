<?php
declare(strict_types=1);

namespace Vie\Http;

use Vie\Http\Controllers\ActivityLogController;
use Vie\Http\Controllers\ApiAccess\ApiKeyController;
use Vie\Http\Controllers\ApiAccess\DocsController;
use Vie\Http\Controllers\ApiAccess\ExternalTokenController;
use Vie\Http\Controllers\AuthController;
use Vie\Http\Controllers\BackupController;
use Vie\Http\Controllers\BookingQuoteController;
use Vie\Http\Controllers\PublicBookingQuoteController;
use Vie\Http\Controllers\CouponActionController;
use Vie\Http\Controllers\CouponBulkController;
use Vie\Http\Controllers\CouponController;
use Vie\Http\Controllers\CouponUsageController;
use Vie\Http\Controllers\CustomerController;
use Vie\Http\Controllers\HealthController;
use Vie\Http\Controllers\HotelController;
use Vie\Http\Controllers\InvoiceController;
use Vie\Http\Controllers\MediaController;
use Vie\Http\Controllers\OrderActionController;
use Vie\Http\Controllers\OrderController;
use Vie\Http\Controllers\OrderItemController;
use Vie\Http\Controllers\OrderLookupController;
use Vie\Http\Controllers\PaymentLogController;
use Vie\Http\Controllers\PublicOrderController;
use Vie\Http\Controllers\QuoteController;
use Vie\Http\Controllers\QuoteInquiryController;
use Vie\Http\Controllers\RoomController;
use Vie\Http\Controllers\SettingsController;
use Vie\Http\Controllers\PricingCellsController;
use Vie\Http\Controllers\PricingMatrixController;
use Vie\Http\Controllers\PublicRoomPriceController;
use Vie\Http\Controllers\ReportsController;
use Vie\Http\Controllers\UserController;
use Vie\Http\Controllers\RoomPriceBulkController;
use Vie\Http\Controllers\RoomPriceController;
use Vie\Http\Controllers\SepayWebhookController;
use Vie\Http\Controllers\SurchargeController;
use Vie\Http\Controllers\SurchargePriceBulkController;
use Vie\Http\Controllers\SurchargePriceController;
use Vie\Http\Controllers\TicketPriceBulkController;
use Vie\Http\Controllers\TicketPriceController;
use Vie\Http\Controllers\TokenController;
use Vie\Service\Auth\ApiKey\ApiKeyGate;
use Vie\Service\Auth\AuthMiddleware;
use Vie\Service\Auth\RoleInstaller;

final class RestRouter
{
    public static function register(): void
    {
        ApiKeyGate::register();
        AuthMiddleware::register();
        RestErrorEnvelope::register();
        self::registerNoCacheControl();
        self::registerApiAccess();
        self::registerBookingQuotes();

        // Public routes — no auth required
        register_rest_route(VIE_API_NAMESPACE, '/health', [
            'methods'             => 'GET',
            'callback'            => [HealthController::class, 'handle'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/quote', [
            'methods'             => 'POST',
            'callback'            => [QuoteController::class, 'quote'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/coupons/validate', [
            'methods'             => 'POST',
            'callback'            => [CouponActionController::class, 'validateCoupon'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/orders/lookup', [
            'methods'             => 'GET',
            'callback'            => [OrderLookupController::class, 'lookup'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/public/orders', [
            'methods'             => 'POST',
            'callback'            => [PublicOrderController::class, 'create'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/public/orders/checkout', [
            'methods'             => 'POST',
            'callback'            => [PublicOrderController::class, 'checkout'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/public/quote-inquiries', [
            'methods'             => 'POST',
            'callback'            => [QuoteInquiryController::class, 'create'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/public/room-prices', [
            'methods'             => 'GET',
            'callback'            => [PublicRoomPriceController::class, 'index'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(VIE_API_NAMESPACE, '/payments/sepay/webhook', [
            'methods'             => 'POST',
            'callback'            => [SepayWebhookController::class, 'handle'],
            'permission_callback' => '__return_true',  // HMAC verified inside controller
        ]);

        // Auth endpoints — public except /me
        register_rest_route(VIE_API_NAMESPACE, '/auth/login', [
            'methods'             => 'POST',
            'callback'            => [AuthController::class, 'login'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/auth/refresh', [
            'methods'             => 'POST',
            'callback'            => [AuthController::class, 'refresh'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/auth/logout', [
            'methods'             => 'POST',
            'callback'            => [AuthController::class, 'logout'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/auth/me', [
            'methods'             => 'GET',
            'callback'            => [AuthController::class, 'me'],
            'permission_callback' => AuthMiddleware::requireLogin(),
        ]);

        // Inventory (khách sạn + loại phòng) — cần vie_manage_inventory.
        // Giá (bảng giá/phụ thu/vé) tách riêng — cần vie_manage_pricing (chỉ admin).
        $inv   = 'vie_manage_inventory';
        $price = 'vie_manage_pricing';
        self::crudWithCaps('hotels', HotelController::class, $inv, $inv);
        self::crudWithCaps('rooms', RoomController::class, $inv, $inv);
        self::crudWithCaps('room-prices', RoomPriceController::class, $price, $price);
        self::crudWithCaps('surcharges', SurchargeController::class, $price, $price);
        self::crudWithCaps('surcharge-prices', SurchargePriceController::class, $price, $price);
        self::crudWithCaps('ticket-prices', TicketPriceController::class, $price, $price);

        // Customers
        self::crudWithCaps('customers', CustomerController::class, 'vie_manage_customers', 'vie_manage_customers');

        // Orders — viewable by sales (filtered via queryScope); creatable by sales+
        self::crudWithCaps('orders', OrderController::class, 'vie_create_orders', 'vie_view_own_orders');

        // Order drafts — lưu nháp đơn (status='draft'); cùng cap với tạo đơn.
        // 'draft' không khớp regex \d+ nên không đụng route '/orders/{id}'.
        register_rest_route(VIE_API_NAMESPACE, '/orders/draft', [
            'methods'             => 'POST',
            'callback'            => [OrderController::class, 'storeDraft'],
            'permission_callback' => AuthMiddleware::requireCap('vie_create_orders'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/orders/draft/(?P<id>\\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [OrderController::class, 'showDraft'],
                'permission_callback' => AuthMiddleware::requireCap('vie_create_orders'),
            ],
            [
                'methods'             => 'PUT,PATCH',
                'callback'            => [OrderController::class, 'updateDraft'],
                'permission_callback' => AuthMiddleware::requireCap('vie_create_orders'),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [OrderController::class, 'destroyDraft'],
                'permission_callback' => AuthMiddleware::requireCap('vie_create_orders'),
            ],
        ]);

        // Order items — READ-ONLY. Tạo/sửa/xoá phải đi qua OrderService (tồn kho + tổng tiền).
        self::readOnlyWithCaps('order-items', OrderItemController::class, 'vie_view_own_orders');

        // Coupons
        self::crudWithCaps('coupons', CouponController::class, 'vie_manage_coupons', 'vie_manage_coupons');

        // Coupons — sinh mã hàng loạt (đăng ký trước /coupons/{id} không cần thiết:
        // pattern id chỉ khớp chữ số nên 'bulk-generate' không đụng route CRUD).
        register_rest_route(VIE_API_NAMESPACE, '/coupons/bulk-generate', [
            'methods'             => 'POST',
            'callback'            => [CouponBulkController::class, 'generate'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_coupons'),
        ]);

        // Payments — view all caps, manage caps
        self::readAndCreateWithCaps('payments', PaymentLogController::class, 'vie_manage_payments', 'vie_view_all_orders');

        // Coupon usage
        self::listAndCreateWithCaps('coupon-usage', CouponUsageController::class, 'vie_manage_coupons', 'vie_manage_coupons');

        // Tokens — view audit only
        self::readAndDeleteWithCaps('tokens', TokenController::class, 'vie_view_audit', 'vie_view_audit');

        // Activity log
        self::readOnlyWithCaps('activity-log', ActivityLogController::class, 'vie_view_audit');

        // Order actions
        register_rest_route(VIE_API_NAMESPACE, '/orders/(?P<id>\\d+)/cancel', [
            'methods'             => 'POST',
            'callback'            => [OrderActionController::class, 'cancel'],
            'permission_callback' => AuthMiddleware::requireCap('vie_cancel_orders'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/orders/(?P<id>\\d+)/transition', [
            'methods'             => 'POST',
            'callback'            => [OrderActionController::class, 'transition'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_orders'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/orders/(?P<id>\\d+)/send-checkin-code', [
            'methods'             => 'POST',
            'callback'            => [OrderActionController::class, 'sendCheckinCode'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_orders'),
        ]);

        // Invoice — JSON data for Vue-rendered preview (primary)
        register_rest_route(VIE_API_NAMESPACE, '/orders/(?P<id>\\d+)/invoice/data', [
            'methods'             => 'GET',
            'callback'            => [InvoiceController::class, 'data'],
            'permission_callback' => AuthMiddleware::requireCap('vie_print_order'),
        ]);
        // Invoice — server-rendered PDF stream (fallback/legacy via dompdf)
        register_rest_route(VIE_API_NAMESPACE, '/orders/(?P<id>\\d+)/invoice', [
            'methods'             => 'GET',
            'callback'            => [InvoiceController::class, 'pdf'],
            'permission_callback' => AuthMiddleware::requireCap('vie_print_order'),
        ]);

        // Phase 8: room price bulk upsert
        register_rest_route(VIE_API_NAMESPACE, '/room-prices/bulk', [
            'methods'             => 'POST',
            'callback'            => [RoomPriceBulkController::class, 'bulk'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_pricing'),
        ]);

        // Backup & Restore (admin only)
        register_rest_route(VIE_API_NAMESPACE, '/backup/tables', [
            'methods'             => 'GET',
            'callback'            => [BackupController::class, 'tables'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_backup'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/backup/export', [
            'methods'             => 'POST',
            'callback'            => [BackupController::class, 'export'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_backup'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/backup/restore', [
            'methods'             => 'POST',
            'callback'            => [BackupController::class, 'restore'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_backup'),
        ]);

        // Phase 17: unified pricing matrix endpoints
        register_rest_route(VIE_API_NAMESPACE, '/pricing/matrix', [
            'methods'             => 'GET',
            'callback'            => [PricingMatrixController::class, 'index'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_pricing'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/pricing/cells', [
            'methods'             => 'POST',
            'callback'            => [PricingCellsController::class, 'save'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_pricing'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/surcharge-prices/bulk', [
            'methods'             => 'POST',
            'callback'            => [SurchargePriceBulkController::class, 'bulk'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_pricing'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/ticket-prices/bulk', [
            'methods'             => 'POST',
            'callback'            => [TicketPriceBulkController::class, 'bulk'],
            'permission_callback' => AuthMiddleware::requireCap('vie_manage_pricing'),
        ]);

        // Phase 18: reports + users lookup
        register_rest_route(VIE_API_NAMESPACE, '/users', [
            [
                'methods'             => 'GET',
                'callback'            => [UserController::class, 'index'],
                'permission_callback' => AuthMiddleware::requireCap('vie_view_reports'),
            ],
            [
                'methods'             => 'POST',
                'callback'            => [UserController::class, 'store'],
                'permission_callback' => AuthMiddleware::requireCap('vie_manage_users'),
            ],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/users/(?P<id>\\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [UserController::class, 'show'],
                'permission_callback' => AuthMiddleware::requireCap('vie_manage_users'),
            ],
            [
                'methods'             => 'PUT,PATCH',
                'callback'            => [UserController::class, 'update'],
                'permission_callback' => AuthMiddleware::requireCap('vie_manage_users'),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [UserController::class, 'destroy'],
                'permission_callback' => AuthMiddleware::requireCap('vie_manage_users'),
            ],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/reports/by-hotel', [
            'methods'             => 'GET',
            'callback'            => [ReportsController::class, 'byHotel'],
            'permission_callback' => AuthMiddleware::requireCap('vie_view_reports'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/reports/orders-export', [
            'methods'             => 'GET',
            'callback'            => [ReportsController::class, 'ordersDetailedExport'],
            'permission_callback' => AuthMiddleware::requireCap('vie_view_all_orders'),
        ]);

        // Phase 11: settings
        $manageSettings = AuthMiddleware::requireCap('vie_manage_settings');
        register_rest_route(VIE_API_NAMESPACE, '/settings/general', [
            ['methods' => 'GET', 'callback' => [SettingsController::class, 'getGeneral'],   'permission_callback' => $manageSettings],
            ['methods' => 'PUT', 'callback' => [SettingsController::class, 'updateGeneral'],'permission_callback' => $manageSettings],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/settings/email', [
            ['methods' => 'GET', 'callback' => [SettingsController::class, 'getEmail'],   'permission_callback' => $manageSettings],
            ['methods' => 'PUT', 'callback' => [SettingsController::class, 'updateEmail'],'permission_callback' => $manageSettings],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/settings/email/test', [
            'methods'             => 'POST',
            'callback'            => [SettingsController::class, 'testEmail'],
            'permission_callback' => $manageSettings,
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/settings/sepay', [
            ['methods' => 'GET', 'callback' => [SettingsController::class, 'getSepay'],   'permission_callback' => $manageSettings],
            ['methods' => 'PUT', 'callback' => [SettingsController::class, 'updateSepay'],'permission_callback' => $manageSettings],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/settings/invoice', [
            ['methods' => 'GET', 'callback' => [InvoiceController::class, 'getSettings'],   'permission_callback' => $manageSettings],
            ['methods' => 'PUT', 'callback' => [InvoiceController::class, 'updateSettings'],'permission_callback' => $manageSettings],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/settings/order-sources', [
            ['methods' => 'GET', 'callback' => [SettingsController::class, 'getSources'],   'permission_callback' => AuthMiddleware::requireLogin()],
            ['methods' => 'PUT', 'callback' => [SettingsController::class, 'updateSources'],'permission_callback' => $manageSettings],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/settings/hotel-sync/run', [
            'methods'             => 'POST',
            'callback'            => [SettingsController::class, 'runHotelSync'],
            'permission_callback' => $manageSettings,
        ]);

        // Phase 14: media library
        $manageMedia = AuthMiddleware::requireCap('vie_manage_media');
        register_rest_route(VIE_API_NAMESPACE, '/media', [
            ['methods' => 'GET',  'callback' => [MediaController::class, 'index'], 'permission_callback' => $manageMedia],
            ['methods' => 'POST', 'callback' => [MediaController::class, 'store'], 'permission_callback' => $manageMedia],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/media/(?P<id>\\d+)', [
            ['methods' => 'GET',        'callback' => [MediaController::class, 'show'],    'permission_callback' => $manageMedia],
            ['methods' => 'PUT,PATCH',  'callback' => [MediaController::class, 'update'],  'permission_callback' => $manageMedia],
            ['methods' => 'DELETE',     'callback' => [MediaController::class, 'destroy'], 'permission_callback' => $manageMedia],
        ]);
    }

    /** Khoá API, token và tài liệu cho ứng dụng/hệ thống bên ngoài. */
    private static function registerApiAccess(): void
    {
        $manageKeys = AuthMiddleware::requireTokenCap(RoleInstaller::CAP_MANAGE_API);
        register_rest_route(VIE_API_NAMESPACE, '/api-keys', [
            ['methods' => 'GET',  'callback' => [ApiKeyController::class, 'index'], 'permission_callback' => $manageKeys],
            ['methods' => 'POST', 'callback' => [ApiKeyController::class, 'store'], 'permission_callback' => $manageKeys],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/api-keys/scopes', [
            'methods'             => 'GET',
            'callback'            => [ApiKeyController::class, 'scopes'],
            'permission_callback' => $manageKeys,
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/api-keys/(?P<id>\\d+)/revoke', [
            'methods'             => 'POST',
            'callback'            => [ApiKeyController::class, 'revoke'],
            'permission_callback' => $manageKeys,
        ]);

        // Không dùng cookie: ứng dụng/hệ thống bên ngoài tự giữ refresh token.
        foreach (['/auth/token' => 'issue', '/auth/token/refresh' => 'refresh', '/auth/token/revoke' => 'revoke'] as $path => $action) {
            register_rest_route(VIE_API_NAMESPACE, $path, [
                'methods'             => 'POST',
                'callback'            => [ExternalTokenController::class, $action],
                'permission_callback' => '__return_true',
            ]);
        }

        register_rest_route(VIE_API_NAMESPACE, '/docs/openapi', [
            'methods'             => 'GET',
            'callback'            => [DocsController::class, 'openapi'],
            'permission_callback' => AuthMiddleware::requireCap(RoleInstaller::CAP_MANAGE_API),
        ]);
    }

    /** Quote APIs have their own permissions and never expose a public list. */
    private static function registerBookingQuotes(): void
    {
        $read = AuthMiddleware::requireAnyCap('vie_view_own_booking_quotes', 'vie_view_all_booking_quotes');
        $write = AuthMiddleware::requireCap('vie_create_booking_quotes');

        register_rest_route(VIE_API_NAMESPACE, '/booking-quotes', [
            ['methods' => 'GET', 'callback' => [BookingQuoteController::class, 'index'], 'permission_callback' => $read],
            ['methods' => 'POST', 'callback' => [BookingQuoteController::class, 'store'], 'permission_callback' => $write],
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/booking-quotes/(?P<id>\\d+)', [
            ['methods' => 'GET', 'callback' => [BookingQuoteController::class, 'show'], 'permission_callback' => $read],
            ['methods' => 'PUT,PATCH', 'callback' => [BookingQuoteController::class, 'update'], 'permission_callback' => $write],
        ]);
        foreach (['publish', 'revoke', 'duplicate'] as $action) {
            register_rest_route(VIE_API_NAMESPACE, '/booking-quotes/(?P<id>\\d+)/' . $action, [
                'methods' => 'POST',
                'callback' => [BookingQuoteController::class, $action],
                'permission_callback' => $write,
            ]);
        }
        register_rest_route(VIE_API_NAMESPACE, '/booking-quotes/(?P<id>\\d+)/payment-review/resolve', [
            'methods'             => 'POST',
            'callback'            => [BookingQuoteController::class, 'resolvePaymentReview'],
            'permission_callback' => $write,
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/booking-quotes/(?P<id>\\d+)/order-draft', [
            'methods' => 'POST',
            'callback' => [BookingQuoteController::class, 'orderDraft'],
            'permission_callback' => AuthMiddleware::requireCap('vie_create_orders'),
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/public/booking-quotes/(?P<public_id>[a-f0-9]{32})', [
            'methods' => 'GET',
            'callback' => [PublicBookingQuoteController::class, 'show'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route(VIE_API_NAMESPACE, '/public/booking-quotes/(?P<public_id>[a-f0-9]{32})/checkout', [
            'methods' => 'POST',
            'callback' => [PublicBookingQuoteController::class, 'checkout'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Ngăn mọi tầng cache (LiteSpeed/Varnish/Cloudflare/browser + cache plugin)
     * lưu response động của API vie/v1. SPA dùng JWT Bearer (không tạo cookie
     * wordpress_logged_in_*) nên LiteSpeed coi request là "khách vãng lai" và
     * cache theo URL → trả dữ liệu cũ và rò rỉ dữ liệu chéo giữa các user.
     */
    private static function registerNoCacheControl(): void
    {
        add_filter('rest_post_dispatch', static function ($response, $server, $request) {
            $route = ltrim((string) $request->get_route(), '/');
            if ($route !== VIE_API_NAMESPACE && !str_starts_with($route, VIE_API_NAMESPACE . '/')) {
                return $response;
            }
            if ($response instanceof \WP_REST_Response) {
                $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
                $response->header('Pragma', 'no-cache');
                $response->header('Vary', 'Origin, Authorization, X-API-Key');
            }
            // Tín hiệu authoritative cho LiteSpeed (server đọc X-LiteSpeed-Cache-Control).
            do_action('litespeed_control_set_nocache', 'vie/v1 dynamic API');
            // Tương thích W3TC / WP Rocket / WP Super Cache.
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            return $response;
        }, 10, 3);
    }

    private static function crudWithCaps(string $resource, string $controller, string $manageCap, string $viewCap): void
    {
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'index'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
            [
                'methods'             => 'POST',
                'callback'            => self::guardRepositoryErrors([$controller, 'store']),
                'permission_callback' => AuthMiddleware::requireCap($manageCap),
            ],
        ]);

        register_rest_route(VIE_API_NAMESPACE, "/{$resource}/(?P<id>\\d+)", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'show'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
            [
                'methods'             => 'PUT,PATCH',
                'callback'            => self::guardRepositoryErrors([$controller, 'update']),
                'permission_callback' => AuthMiddleware::requireCap($manageCap),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => self::guardRepositoryErrors([$controller, 'destroy']),
                'permission_callback' => AuthMiddleware::requireCap($manageCap),
            ],
        ]);
    }

    /**
     * Chuyển RepositoryException (vd trùng UNIQUE KEY trên phone/code/slug hoặc lỗi SQL)
     * thành JSON ResponseEnvelope thay vì để lọt uncaught exception / lộ raw SQL error.
     */
    private static function guardRepositoryErrors(callable $callback): \Closure
    {
        return static function (\WP_REST_Request $request) use ($callback) {
            try {
                return $callback($request);
            } catch (\Vie\Repository\RepositoryException $e) {
                $msg = $e->getMessage();
                if (stripos($msg, 'Duplicate entry') !== false) {
                    $field = null;
                    if (preg_match("/for key '(?:[^']*\\.)?([^']+)'/i", $msg, $m)) {
                        $key = strtolower($m[1]);
                        foreach (['phone', 'code', 'slug', 'email'] as $col) {
                            if (str_contains($key, $col)) {
                                $field = $col;
                                break;
                            }
                        }
                    }
                    return \Vie\Support\ResponseEnvelope::error([
                        ['code' => 'duplicate_entry', 'field' => $field, 'message' => 'Dữ liệu bị trùng lặp với bản ghi đã tồn tại'],
                    ], 409);
                }
                $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
                error_log(sprintf('[vie][cid:%s] RepositoryException: %s', $cid, $msg));
                return \Vie\Support\ResponseEnvelope::error([
                    [
                        'code'    => 'database_error',
                        'field'   => null,
                        'message' => 'Không thể lưu dữ liệu, vui lòng thử lại',
                        'meta'    => ['correlation_id' => $cid],
                    ],
                ], 500);
            }
        };
    }

    private static function readAndCreateWithCaps(string $resource, string $controller, string $manageCap, string $viewCap): void
    {
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'index'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$controller, 'store'],
                'permission_callback' => AuthMiddleware::requireCap($manageCap),
            ],
        ]);
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}/(?P<id>\\d+)", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'show'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
        ]);
    }

    private static function listAndCreateWithCaps(string $resource, string $controller, string $manageCap, string $viewCap): void
    {
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'index'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
            [
                'methods'             => 'POST',
                'callback'            => [$controller, 'store'],
                'permission_callback' => AuthMiddleware::requireCap($manageCap),
            ],
        ]);
    }

    private static function readAndDeleteWithCaps(string $resource, string $controller, string $manageCap, string $viewCap): void
    {
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'index'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
        ]);
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}/(?P<id>\\d+)", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'show'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [$controller, 'destroy'],
                'permission_callback' => AuthMiddleware::requireCap($manageCap),
            ],
        ]);
    }

    private static function readOnlyWithCaps(string $resource, string $controller, string $viewCap): void
    {
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'index'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
        ]);
        register_rest_route(VIE_API_NAMESPACE, "/{$resource}/(?P<id>\\d+)", [
            [
                'methods'             => 'GET',
                'callback'            => [$controller, 'show'],
                'permission_callback' => AuthMiddleware::requireCap($viewCap),
            ],
        ]);
    }
}
