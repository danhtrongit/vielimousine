<?php
declare(strict_types=1);

/**
 * Unit tests for AUTH-6, AUTH-7, AUTH-12, and PUBB-8:
 * - OrderController::store/update sales_user_id & partner_payment_status guards
 * - OrderActionController::cancel refund_amount capability check (vie_manage_payments)
 * - PublicOrderController::create RateLimiter + ClientIp trusted proxy resolution
 */

namespace {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'Vie\\')) {
            $rel  = str_replace('\\', '/', substr($class, 4));
            $file = __DIR__ . '/../../src/' . $rel . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });

    final class OrderAuthPublicTestClock
    {
        public static int $now = 1_000;
    }

    final class OrderAuthPublicTestState
    {
        public static int $currentUserId = 0;
        /** @var array<int, array{roles: string[], caps: string[]}> */
        public static array $users = [];
        /** @var string[] */
        public static array $trustedProxies = [];
        /** @var array<string, array{value: mixed, expires: int}> */
        public static array $transients = [];
        /** @var array<int, bool> */
        public static array $existingRooms = [10 => true];
    }

    final class WP_REST_Response
    {
        private array $headers = [];

        public function __construct(private mixed $data = [], private int $status = 200)
        {
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function get_headers(): array
        {
            return $this->headers;
        }
    }

    final class WP_REST_Request
    {
        private array $params = [];
        private mixed $jsonParams = null;
        private array $headers = [];

        public function __construct(string $method = 'GET', string $route = '')
        {
        }

        public function set_param(string $key, mixed $val): void
        {
            $this->params[$key] = $val;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function set_json_params(mixed $data): void
        {
            $this->jsonParams = $data;
        }

        public function get_json_params(): mixed
        {
            return $this->jsonParams;
        }

        public function set_header(string $key, string $value): void
        {
            $this->headers[strtolower($key)] = $value;
        }

        public function get_header(string $key): ?string
        {
            return $this->headers[strtolower($key)] ?? null;
        }
    }

    function wp_generate_uuid4(): string
    {
        return 'test-uuid';
    }

    function wp_date(string $format): string
    {
        return '2026-11-24T00:00:00+07:00';
    }

    function is_email(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    function get_current_user_id(): int
    {
        return OrderAuthPublicTestState::$currentUserId;
    }

    function user_can(int $userId, string $cap): bool
    {
        $u = OrderAuthPublicTestState::$users[$userId] ?? null;
        return $u !== null && in_array($cap, $u['caps'], true);
    }

    function current_user_can(string $cap): bool
    {
        return user_can(OrderAuthPublicTestState::$currentUserId, $cap);
    }

    function get_userdata(int $userId): object|false
    {
        $u = OrderAuthPublicTestState::$users[$userId] ?? null;
        if ($u === null) {
            return false;
        }
        return (object) [
            'ID'    => $userId,
            'roles' => $u['roles'],
        ];
    }

    function get_transient(string $key): mixed
    {
        $entry = OrderAuthPublicTestState::$transients[$key] ?? null;
        if ($entry === null) {
            return false;
        }
        if ($entry['expires'] > 0 && $entry['expires'] <= OrderAuthPublicTestClock::$now) {
            unset(OrderAuthPublicTestState::$transients[$key]);
            return false;
        }
        return $entry['value'];
    }

    function set_transient(string $key, mixed $value, int $expiration = 0): bool
    {
        OrderAuthPublicTestState::$transients[$key] = [
            'value'   => $value,
            'expires' => $expiration > 0 ? OrderAuthPublicTestClock::$now + $expiration : 0,
        ];
        return true;
    }

    $GLOBALS['wpdb'] = new class {
        public string $prefix = 'wp_';

        public function prepare(string $sql, mixed ...$args): string
        {
            $idx = 0;
            return (string) preg_replace_callback('/%[sd]/', static function () use (&$idx, $args): string {
                return (string) ($args[$idx++] ?? '');
            }, $sql);
        }

        public function get_var(string $sql): mixed
        {
            if (preg_match('/FROM\s+wp_vie_room\s+WHERE\s+id\s*=\s*(\d+)/i', $sql, $m)) {
                return isset(OrderAuthPublicTestState::$existingRooms[(int) $m[1]]) ? '1' : null;
            }
            return null;
        }
    };

    final class OrderAuthStubAuthSettings
    {
        public function trustedProxies(): array
        {
            return OrderAuthPublicTestState::$trustedProxies;
        }
    }

    final class OrderAuthStubOrderRepository
    {
        /** @var array<int, array<string, mixed>> */
        public array $orders = [];
        public ?array $lastUpdatedPatch = null;

        public function find(int $id): ?array
        {
            return $this->orders[$id] ?? null;
        }

        public function canUserViewOrder(int $userId, array $order): bool
        {
            if (user_can($userId, 'vie_view_all_orders')) {
                return true;
            }
            if (user_can($userId, 'vie_view_own_orders')) {
                return (int) ($order['sales_user_id'] ?? 0) === $userId;
            }
            return false;
        }

        public function update(int $id, array $patch): array
        {
            $this->lastUpdatedPatch = $patch;
            $this->orders[$id] = array_merge($this->orders[$id], $patch);
            return $this->orders[$id];
        }
    }

    final class OrderAuthStubOrderService
    {
        public ?\Vie\DTO\OrderRequest $lastCreateReq = null;
        /** @var array<int, array{reason: string, actor: int, refund: int}> */
        public array $cancels = [];

        public function create(\Vie\DTO\OrderRequest $req): array
        {
            $this->lastCreateReq = $req;
            $salesId = $req->salesUserId ?? (get_current_user_id() ?: null);
            return [
                'id'             => 501,
                'code'           => 'VIE2611240001AAAA',
                'sales_user_id'  => $salesId,
                'status'         => 'pending',
                'payment_status' => 'pending',
                'total'          => 2_000_000,
                'paid_amount'    => 0,
                'cost_total'     => 0,
                'profit_total'   => 2_000_000,
                'ip'             => $req->ip,
                'items'          => [],
                'payments'       => [],
            ];
        }

        public function cancel(int $orderId, string $reason, int $actorUserId = 0, int $refundAmount = 0): array
        {
            $this->cancels[$orderId] = [
                'reason' => $reason,
                'actor'  => $actorUserId,
                'refund' => $refundAmount,
            ];
            return [
                'id'             => $orderId,
                'status'         => 'cancelled',
                'cancel_reason'  => $reason,
                'paid_amount'    => max(0, 1_000_000 - $refundAmount),
                'cost_total'     => 0,
                'profit_total'   => 1_000_000,
                'items'          => [],
                'refund'         => ['refund_amount' => $refundAmount],
            ];
        }
    }
}

namespace Vie\Http {
    function time(): int
    {
        return \OrderAuthPublicTestClock::$now;
    }
}

namespace {
    use Vie\Container;
    use Vie\Http\Controllers\OrderActionController;
    use Vie\Http\Controllers\OrderController;
    use Vie\Http\Controllers\PublicOrderController;
    use Vie\Service\Auth\RoleInstaller;

    $pass = 0;
    $fail = 0;
    $assert = static function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail): void {
        if ($cond) {
            echo "  ✓ {$name}\n";
            $pass++;
            return;
        }
        echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    };

    OrderAuthPublicTestState::$users = [
        1 => [
            'roles' => ['administrator'],
            'caps'  => array_merge(RoleInstaller::ALL_CAPS, [RoleInstaller::CAP_MANAGE_PRICING]),
        ],
        21 => [
            'roles' => [RoleInstaller::ROLE_SALES],
            'caps'  => ['vie_create_orders', 'vie_view_own_orders', 'vie_cancel_orders'],
        ],
        22 => [
            'roles' => [RoleInstaller::ROLE_SALES],
            'caps'  => ['vie_create_orders', 'vie_view_own_orders', 'vie_cancel_orders'],
        ],
        50 => [
            'roles' => ['subscriber'],
            'caps'  => ['read'],
        ],
    ];

    $orderRepo = new OrderAuthStubOrderRepository();
    $orderSvc  = new OrderAuthStubOrderService();

    $wireContainer = static function () use ($orderRepo, $orderSvc): void {
        $ref = new \ReflectionProperty(Container::class, 'instances');
        $ref->setValue(null, [
            'Vie\\Service\\Settings\\AuthSettings' => new OrderAuthStubAuthSettings(),
            'Vie\\Repository\\OrderRepository'     => $orderRepo,
            'Vie\\Service\\Order\\OrderService'    => $orderSvc,
        ]);
    };
    $wireContainer();

    $baseOrderPayload = [
        'customer' => ['phone' => '0901234567', 'name' => 'Khách Test'],
        'source'   => 'admin',
        'items'    => [[
            'room_id'      => 10,
            'booking_type' => 'room',
            'checkin'      => '2026-12-01',
            'checkout'     => '2026-12-03',
            'adults'       => 2,
        ]],
    ];

    // --- AUTH-6: store() ---
    OrderAuthPublicTestState::$currentUserId = 21;
    $_SERVER['REMOTE_ADDR'] = '198.51.100.5';
    $req = new WP_REST_Request('POST', '/orders');
    $req->set_json_params(array_merge($baseOrderPayload, ['sales_user_id' => 22]));
    $resp = OrderController::store($req);
    $assert('AUTH-6: sales POST with other sales_user_id succeeds (201)', $resp->get_status() === 201);
    $assert('AUTH-6: sales POST forces sales_user_id to current user (21)', $orderSvc->lastCreateReq?->salesUserId === 21);

    OrderAuthPublicTestState::$currentUserId = 1;
    $reqAdminValid = new WP_REST_Request('POST', '/orders');
    $reqAdminValid->set_json_params(array_merge($baseOrderPayload, ['sales_user_id' => 22]));
    $respAdminValid = OrderController::store($reqAdminValid);
    $assert('AUTH-6: admin POST with valid vie_sales user succeeds (201)', $respAdminValid->get_status() === 201);
    $assert('AUTH-6: admin POST preserves target sales_user_id (22)', $orderSvc->lastCreateReq?->salesUserId === 22);

    $reqAdminNonVie = new WP_REST_Request('POST', '/orders');
    $reqAdminNonVie->set_json_params(array_merge($baseOrderPayload, ['sales_user_id' => 50]));
    $respAdminNonVie = OrderController::store($reqAdminNonVie);
    $assert('AUTH-6: admin POST with non-vie subscriber user rejected (422)', $respAdminNonVie->get_status() === 422);

    $reqAdminMissing = new WP_REST_Request('POST', '/orders');
    $reqAdminMissing->set_json_params(array_merge($baseOrderPayload, ['sales_user_id' => 9999]));
    $respAdminMissing = OrderController::store($reqAdminMissing);
    $assert('AUTH-6: admin POST with non-existent user rejected (422)', $respAdminMissing->get_status() === 422);

    // --- AUTH-6: update() ---
    $orderRepo->orders[100] = [
        'id'                     => 100,
        'sales_user_id'          => 21,
        'partner_payment_status' => 'not_created',
        'internal_note'          => '',
        'voucher_code'           => null,
        'status'                 => 'pending',
    ];

    OrderAuthPublicTestState::$currentUserId = 21;
    $putSales = new WP_REST_Request('PUT', '/orders/100');
    $putSales->set_param('id', 100);
    $putSales->set_json_params([
        'sales_user_id'          => 1,
        'partner_payment_status' => 'paid',
        'internal_note'          => 'Khách cần tầng cao',
        'voucher_code'           => 'VCH-01',
    ]);
    $respPutSales = OrderController::update($putSales);
    $assert('AUTH-6: sales PUT succeeds (200)', $respPutSales->get_status() === 200);
    $assert('AUTH-6: sales PUT ignores sales_user_id', (int) $orderRepo->orders[100]['sales_user_id'] === 21);
    $assert('AUTH-6: sales PUT ignores partner_payment_status', $orderRepo->orders[100]['partner_payment_status'] === 'not_created');
    $assert('AUTH-6: sales PUT keeps internal_note & voucher_code editable', $orderRepo->orders[100]['internal_note'] === 'Khách cần tầng cao' && $orderRepo->orders[100]['voucher_code'] === 'VCH-01');

    OrderAuthPublicTestState::$currentUserId = 1;
    $putAdminBadEnum = new WP_REST_Request('PUT', '/orders/100');
    $putAdminBadEnum->set_param('id', 100);
    $putAdminBadEnum->set_json_params(['partner_payment_status' => 'arbitrary_status']);
    $assert('AUTH-6: admin PUT rejects invalid partner_payment_status enum (422)', OrderController::update($putAdminBadEnum)->get_status() === 422);

    $putAdminOk = new WP_REST_Request('PUT', '/orders/100');
    $putAdminOk->set_param('id', 100);
    $putAdminOk->set_json_params(['sales_user_id' => 22, 'partner_payment_status' => 'paid']);
    $assert('AUTH-6: admin PUT updates sales_user_id & valid partner_payment_status (200)', OrderController::update($putAdminOk)->get_status() === 200);
    $assert('AUTH-6: admin PUT persisted both fields', (int) $orderRepo->orders[100]['sales_user_id'] === 22 && $orderRepo->orders[100]['partner_payment_status'] === 'paid');

    // --- AUTH-7: cancel() refund capability ---
    $orderRepo->orders[101] = [
        'id'            => 101,
        'sales_user_id' => 21,
        'status'        => 'confirmed',
        'paid_amount'   => 1_000_000,
    ];
    OrderAuthPublicTestState::$currentUserId = 21;
    $cancelSalesRefund = new WP_REST_Request('POST', '/orders/101/cancel');
    $cancelSalesRefund->set_param('id', 101);
    $cancelSalesRefund->set_json_params(['reason' => 'Khách đổi lịch', 'refund_amount' => 500_000]);
    $respCancelDenied = OrderActionController::cancel($cancelSalesRefund);
    $assert('AUTH-7: sales cancel with refund_amount > 0 returns 403 forbidden', $respCancelDenied->get_status() === 403);
    $assert('AUTH-7: denied cancel does not invoke OrderService::cancel', !isset($orderSvc->cancels[101]));

    $cancelSalesZero = new WP_REST_Request('POST', '/orders/101/cancel');
    $cancelSalesZero->set_param('id', 101);
    $cancelSalesZero->set_json_params(['reason' => 'Khách đổi lịch', 'refund_amount' => 0]);
    $respCancelZero = OrderActionController::cancel($cancelSalesZero);
    $assert('AUTH-7: sales cancel with refund_amount = 0 returns 200', $respCancelZero->get_status() === 200);
    $assert('AUTH-7: sales cancel recorded refund = 0', ($orderSvc->cancels[101]['refund'] ?? -1) === 0);

    OrderAuthPublicTestState::$currentUserId = 1;
    $cancelAdminRefund = new WP_REST_Request('POST', '/orders/101/cancel');
    $cancelAdminRefund->set_param('id', 101);
    $cancelAdminRefund->set_json_params(['reason' => 'Hoàn tiền khách', 'refund_amount' => 500_000]);
    $respCancelAdmin = OrderActionController::cancel($cancelAdminRefund);
    $assert('AUTH-7: admin cancel with refund_amount > 0 returns 200', $respCancelAdmin->get_status() === 200);
    $assert('AUTH-7: admin cancel passes refund_amount to OrderService', ($orderSvc->cancels[101]['refund'] ?? 0) === 500_000);

    // --- AUTH-12 & PUBB-8: PublicOrderController trusted proxy IP + fixed window ---
    OrderAuthPublicTestState::$currentUserId = 0;
    OrderAuthPublicTestState::$transients = [];
    OrderAuthPublicTestState::$trustedProxies = ['10.0.0.0/8'];
    OrderAuthPublicTestClock::$now = 10_000;

    $publicPayload = [
        'customer' => ['phone' => '0909888777', 'name' => 'Khách Website'],
        'items'    => [[
            'room_id'      => 10,
            'booking_type' => 'room',
            'checkin'      => '2026-12-05',
            'checkout'     => '2026-12-07',
            'adults'       => 2,
        ]],
    ];
    $pubReq = new WP_REST_Request('POST', '/public/orders');
    $pubReq->set_json_params($publicPayload);

    $_SERVER['REMOTE_ADDR'] = '10.1.2.3';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10, 10.1.2.3';

    $statusesA = [];
    for ($i = 0; $i < 5; $i++) {
        // Advance clock inside the 300s window to verify TTL does not slide.
        OrderAuthPublicTestClock::$now = 10_000 + ($i * 50);
        $statusesA[] = PublicOrderController::create($pubReq)->get_status();
    }
    OrderAuthPublicTestClock::$now = 10_250;
    $sixthA = PublicOrderController::create($pubReq);
    $assert('AUTH-12/PUBB-8: first 5 public orders from client A succeed', $statusesA === array_fill(0, 5, 201));
    $assert('AUTH-12/PUBB-8: 6th public order from client A returns 429', $sixthA->get_status() === 429);
    $assert('AUTH-12/PUBB-8: Retry-After reflects remaining fixed window (50s)', ($sixthA->get_headers()['Retry-After'] ?? '') === '50');

    // Client B behind same proxy gets an independent bucket AND stores real client IP.
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.20, 10.1.2.3';
    $firstB = PublicOrderController::create($pubReq);
    $assert('AUTH-12/PUBB-8: client B behind same trusted proxy is not throttled', $firstB->get_status() === 201);
    $assert('AUTH-12/PUBB-8: order records resolved client IP instead of proxy REMOTE_ADDR', $orderSvc->lastCreateReq?->ip === '198.51.100.20');

    // Window for client A expires at 10_000 + 300 = 10_300 (not 10_200 + 300 = 10_500).
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.10, 10.1.2.3';
    OrderAuthPublicTestClock::$now = 10_300;
    $afterWindowA = PublicOrderController::create($pubReq);
    $assert('AUTH-12/PUBB-8: client A bucket resets 300s after first request (no sliding TTL)', $afterWindowA->get_status() === 201);

    echo "\n--- Order auth & public controller: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
