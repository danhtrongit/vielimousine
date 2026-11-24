<?php
declare(strict_types=1);

/**
 * Unit tests for ORD-10 (covering PAY-6 & PUBB-2) and PUBA-11 (backend half):
 * - OrderLookupController hides bank_transfer & sets amount_due=0 for cancelled/no_show/completed/refunded; 404s draft
 * - PublicOrderController::checkout rejects cancelled/no_show/completed/draft/paid/refunded with 409 invalid_state
 * - OrderLookupController returns masked customer_email (or null) without leaking full email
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
    }

    final class WP_REST_Request
    {
        private array $params = [];
        private mixed $jsonParams = null;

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
    }

    function wp_generate_uuid4(): string
    {
        return 'lookup-test-uuid';
    }

    function wp_date(string $format): string
    {
        return '2026-11-24T00:00:00+07:00';
    }

    $GLOBALS['lookup_checkout_transients'] = [];
    function get_transient(string $key): mixed
    {
        return $GLOBALS['lookup_checkout_transients'][$key] ?? false;
    }

    function set_transient(string $key, mixed $val, int $exp = 0): bool
    {
        $GLOBALS['lookup_checkout_transients'][$key] = $val;
        return true;
    }

    function get_option(string $key, mixed $default = false): mixed
    {
        if ($key === 'vie_invoice_settings') {
            return [
                'bank_name'    => 'Vietcombank',
                'bank_code'    => 'VCB',
                'bank_account' => '0123456789',
                'bank_holder'  => 'CONG TY VIE LIMO',
            ];
        }
        return $default;
    }

    final class LookupCheckoutStubOrderRepo
    {
        /** @var array<string, array<string, mixed>> */
        public array $byCode = [];

        public function findByCode(string $code): ?array
        {
            return $this->byCode[$code] ?? null;
        }
    }

    use Vie\Container;
    use Vie\Http\Controllers\OrderLookupController;
    use Vie\Http\Controllers\PublicOrderController;
    use Vie\Service\Payment\BankTransferInstructions;
    use Vie\Service\Settings\InvoiceSettings;

    $orderRepo = new LookupCheckoutStubOrderRepo();
    $ref = new \ReflectionProperty(Container::class, 'instances');
    $ref->setValue(null, [
        'Vie\\Service\\Settings\\AuthSettings' => new class {
            public function trustedProxies(): array
            {
                return [];
            }
        },
        'Vie\\Repository\\OrderRepository'     => $orderRepo,
        'Vie\\Repository\\OrderItemRepository' => new class {
            public function all(array $params = []): array
            {
                return ['data' => []];
            }
        },
        'Vie\\Repository\\RoomRepository'      => new class {
            public function find(int $id): ?array
            {
                return ['name' => 'Deluxe'];
            }
        },
        'Vie\\Repository\\HotelRepository'     => new class {
            public function find(int $id): ?array
            {
                return ['name' => 'Imperial Hotel'];
            }
        },
        BankTransferInstructions::class        => new BankTransferInstructions(new InvoiceSettings()),
    ]);

    $makeOrder = static function (
        string $code,
        string $status,
        string $paymentStatus,
        int $total = 2_000_000,
        int $paid = 0,
        ?string $email = 'khachhang@gmail.com'
    ): array {
        return [
            'id'             => crc32($code) & 0x7fff,
            'code'           => $code,
            'status'         => $status,
            'payment_status' => $paymentStatus,
            'source'         => 'website',
            'checkin'        => '2026-12-10',
            'checkout'       => '2026-12-12',
            'nights'         => 2,
            'adults'         => 2,
            'children'       => 0,
            'subtotal'       => $total,
            'discount'       => 0,
            'total'          => $total,
            'paid_amount'    => $paid,
            'currency'       => 'VND',
            'customer_name'  => 'Nguyễn Văn A',
            'customer_phone' => '0901234567',
            'customer_email' => $email,
            'pickup'         => null,
            'dropoff'        => null,
            'customer_vat'   => null,
        ];
    };

    $orderRepo->byCode = [
        'VIE-PENDING'   => $makeOrder('VIE-PENDING', 'pending', 'pending', 2_000_000, 0, 'khachhang@gmail.com'),
        'VIE-CONFIRMED' => $makeOrder('VIE-CONFIRMED', 'confirmed', 'partial', 2_000_000, 500_000, 'an@gmail.com'),
        'VIE-CANCELLED' => $makeOrder('VIE-CANCELLED', 'cancelled', 'pending', 2_000_000, 0, null),
        'VIE-NOSHOW'    => $makeOrder('VIE-NOSHOW', 'no_show', 'pending', 2_000_000, 0, ''),
        'VIE-COMPLETED' => $makeOrder('VIE-COMPLETED', 'completed', 'partial', 2_000_000, 500_000, 'khachhang@gmail.com'),
        'VIE-REFUNDED'  => $makeOrder('VIE-REFUNDED', 'cancelled', 'refunded', 2_000_000, 0, 'khachhang@gmail.com'),
        'VIE-PENDING-RF'=> $makeOrder('VIE-PENDING-RF', 'pending', 'refunded', 2_000_000, 0, 'khachhang@gmail.com'),
        'VIE-PAID'      => $makeOrder('VIE-PAID', 'confirmed', 'paid', 2_000_000, 2_000_000, 'khachhang@gmail.com'),
        'VIE-DRAFT'     => $makeOrder('VIE-DRAFT', 'draft', 'pending', 2_000_000, 0, 'khachhang@gmail.com'),
    ];

    $lookup = static function (string $code, string $phone = '+84 90 123 4567'): WP_REST_Response {
        $GLOBALS['lookup_checkout_transients'] = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $req = new WP_REST_Request('GET', '/orders/lookup');
        $req->set_param('code', $code);
        $req->set_param('phone', $phone);
        return OrderLookupController::lookup($req);
    };

    $checkout = static function (string $code, string $phone = '090 123 4567'): WP_REST_Response {
        $GLOBALS['lookup_checkout_transients'] = [];
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $req = new WP_REST_Request('POST', '/public/orders/checkout');
        $req->set_json_params(['code' => $code, 'phone' => $phone]);
        return PublicOrderController::checkout($req);
    };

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

    // --- ORD-10 / PAY-6 / PUBB-2: Lookup ---
    $rPending = $lookup('VIE-PENDING');
    $dPending = $rPending->get_data()['data'];
    $assert('Lookup pending order returns amount_due = 2,000,000 and QR instructions',
        $rPending->get_status() === 200 && $dPending['amount_due'] === 2_000_000 && is_array($dPending['bank_transfer'])
    );

    $rConfirmed = $lookup('VIE-CONFIRMED');
    $dConfirmed = $rConfirmed->get_data()['data'];
    $assert('Lookup confirmed partial order returns remaining 1,500,000 and QR instructions',
        $rConfirmed->get_status() === 200 && $dConfirmed['amount_due'] === 1_500_000 && is_array($dConfirmed['bank_transfer'])
    );

    foreach (['VIE-CANCELLED', 'VIE-NOSHOW', 'VIE-COMPLETED', 'VIE-REFUNDED', 'VIE-PENDING-RF'] as $nonPayableCode) {
        $r = $lookup($nonPayableCode);
        $d = $r->get_data()['data'] ?? [];
        $assert("ORD-10/PUBB-2: Lookup {$nonPayableCode} suppresses amount_due and bank_transfer",
            $r->get_status() === 200
            && ($d['amount_due'] ?? -1) === 0
            && array_key_exists('bank_transfer', $d)
            && $d['bank_transfer'] === null
        );
    }

    $rDraft = $lookup('VIE-DRAFT');
    $assert('PUBB-2: Lookup draft order returns 404', $rDraft->get_status() === 404);

    // --- ORD-10 / PAY-6 / PUBB-2: Checkout ---
    $assert('Checkout pending order returns 200', $checkout('VIE-PENDING')->get_status() === 200);
    $assert('Checkout confirmed partial order returns 200', $checkout('VIE-CONFIRMED')->get_status() === 200);

    foreach (['VIE-CANCELLED', 'VIE-NOSHOW', 'VIE-COMPLETED', 'VIE-DRAFT', 'VIE-PAID', 'VIE-REFUNDED', 'VIE-PENDING-RF'] as $blockedCode) {
        $rc = $checkout($blockedCode);
        $errCode = $rc->get_data()['errors'][0]['code'] ?? '';
        $assert("ORD-10/PUBB-2: Checkout {$blockedCode} rejected with 409 invalid_state",
            $rc->get_status() === 409 && $errCode === 'invalid_state'
        );
    }

    // --- PUBA-11: Masked customer_email ---
    $assert('PUBA-11: Lookup masks standard email to first 2 chars + *** + @domain',
        $dPending['customer_email'] === 'kh***@gmail.com'
        && $dPending['customer_email_masked'] === 'kh***@gmail.com'
        && $dPending['has_customer_email'] === true
    );
    $assert('PUBA-11: Lookup masks 2-char local email without exposing full local part',
        $dConfirmed['customer_email'] === 'a***@gmail.com'
        && $dConfirmed['has_customer_email'] === true
    );
    $dNullEmail = $lookup('VIE-CANCELLED')->get_data()['data'];
    $dEmptyEmail = $lookup('VIE-NOSHOW')->get_data()['data'];
    $assert('PUBA-11: Lookup returns null customer_email when missing or empty',
        $dNullEmail['customer_email'] === null
        && $dNullEmail['has_customer_email'] === false
        && $dEmptyEmail['customer_email'] === null
        && $dEmptyEmail['has_customer_email'] === false
    );

    echo "\n--- Order lookup & checkout: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
