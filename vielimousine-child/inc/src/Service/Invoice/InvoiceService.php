<?php
declare(strict_types=1);

namespace Vie\Service\Invoice;

use Dompdf\Dompdf;
use Dompdf\Options;
use Vie\Container;
use Vie\Repository\OrderItemRepository;
use Vie\Repository\OrderRepository;
use Vie\Service\Settings\InvoiceSettings;
use Vie\Support\NumberToText;

final class InvoiceService
{
    private const ALLOC_LOCK_NAME    = 'vie_invoice_alloc';
    private const ALLOC_LOCK_TIMEOUT = 5;

    public function __construct(
        private OrderRepository $orders,
        private OrderItemRepository $items,
        private InvoiceSettings $settings,
    ) {}

    /**
     * Chặn cấp số / in hoá đơn cho đơn nháp hoặc đơn đã huỷ chưa từng có số hoá đơn.
     * Cho phép in lại (kèm watermark ĐÃ HUỶ) nếu đơn đã huỷ nhưng đã được cấp số trước đó.
     *
     * @throws InvoiceNotAllowedException
     */
    public static function assertOrderInvoiceable(array $order): void
    {
        $status   = (string) ($order['status'] ?? '');
        $existing = trim((string) ($order['invoice_number'] ?? ''));

        if ($status === 'draft') {
            throw new InvoiceNotAllowedException('Không thể xuất hoá đơn cho đơn nháp');
        }
        if ($status === 'cancelled' && $existing === '') {
            throw new InvoiceNotAllowedException('Không thể cấp số hoá đơn mới cho đơn đã huỷ');
        }
    }

    /**
     * Return order's invoice_number; allocate + persist if empty.
     *
     * Dùng MySQL advisory lock `GET_LOCK('vie_invoice_alloc', 5)` kết hợp
     * `START TRANSACTION` + `SELECT ... FOR UPDATE` trên cả `vie_order` và
     * `wp_options` (không dùng `LOCK TABLES` để tránh lỗi MySQL 1100 khi đọc/ghi
     * `wp_options` và đảm bảo rollback toàn bộ nếu UPDATE thất bại — giữ dải số
     * hoá đơn liên tục, không trùng, không lỗ theo NĐ 123/2020).
     */
    public function getOrAssignNumber(int $orderId): string
    {
        global $wpdb;
        $table = $wpdb->prefix . 'vie_order';

        // Fast-path: kiểm tra trạng thái + trả ngay nếu đơn đã có số hoá đơn.
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT status, invoice_number FROM {$table} WHERE id = %d LIMIT 1", $orderId),
            ARRAY_A
        );
        if (!is_array($row)) {
            throw new \RuntimeException("Order #{$orderId} not found");
        }
        self::assertOrderInvoiceable($row);

        $existing = trim((string) ($row['invoice_number'] ?? ''));
        if ($existing !== '') {
            return $existing;
        }

        $locked = $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::ALLOC_LOCK_NAME, self::ALLOC_LOCK_TIMEOUT)
        );
        if ((string) $locked !== '1' || (string) $wpdb->last_error !== '') {
            throw new InvoiceLockException('Hệ thống đang cấp số hoá đơn khác, vui lòng thử lại sau giây lát');
        }

        try {
            $wpdb->query('START TRANSACTION');
            try {
                // Re-check dưới khoá để chống race 2 request cùng gọi cho 1 đơn hoặc đơn vừa bị huỷ.
                $lockedRow = $wpdb->get_row(
                    $wpdb->prepare("SELECT status, invoice_number FROM {$table} WHERE id = %d FOR UPDATE", $orderId),
                    ARRAY_A
                );
                if (!is_array($lockedRow)) {
                    throw new \RuntimeException("Order #{$orderId} not found");
                }
                self::assertOrderInvoiceable($lockedRow);

                $existing = trim((string) ($lockedRow['invoice_number'] ?? ''));
                if ($existing !== '') {
                    $wpdb->query('COMMIT');
                    return $existing;
                }

                $number = $this->settings->allocateNumber();
                $result = $wpdb->query(
                    $wpdb->prepare(
                        "UPDATE {$table} SET invoice_number = %s WHERE id = %d AND (invoice_number IS NULL OR invoice_number = '')",
                        $number,
                        $orderId
                    )
                );
                if ($result === false || (string) $wpdb->last_error !== '' || (int) $result === 0) {
                    throw new \RuntimeException('Invoice number UPDATE failed: ' . $wpdb->last_error);
                }

                $wpdb->query('COMMIT');
                return $number;
            } catch (\Throwable $e) {
                $wpdb->query('ROLLBACK');
                if (function_exists('wp_cache_delete')) {
                    wp_cache_delete('vie_invoice_settings', 'options');
                }
                throw $e;
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::ALLOC_LOCK_NAME));
        }
    }

    /**
     * Render order to PDF binary.
     *
     * @param string $template 'receipt' | 'tax_invoice'
     */
    public function renderPdf(int $orderId, string $template): string
    {
        if (!in_array($template, InvoiceSettings::TEMPLATES, true)) {
            throw new \InvalidArgumentException("Invalid template: {$template}");
        }

        $order = $this->orders->find($orderId);
        if ($order === null) {
            throw new \RuntimeException("Order #{$orderId} not found");
        }
        self::assertOrderInvoiceable($order);

        $itemsResp = $this->items->all([
            'order_id' => $orderId,
            'per_page' => 200,
        ]);
        $items = $itemsResp['data'] ?? [];

        // Enrich items with hotel name/address from wp_vie_hotel.
        $hotelMap = $this->fetchHotelMap(array_map(static fn($i) => (int) $i['hotel_id'], $items));
        foreach ($items as &$it) {
            $h = $hotelMap[(int) $it['hotel_id']] ?? null;
            $it['hotel_name']    = $h['name']    ?? $it['name'];
            $it['hotel_address'] = $h['address'] ?? '';
        }
        unset($it);

        $invoiceNumber = $this->getOrAssignNumber($orderId);
        $order['invoice_number'] = $invoiceNumber;

        $cfg = $this->settings->all();

        $html = $this->renderTemplate($template, $order, $items, $cfg);

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper($template === 'receipt' ? 'A5' : 'A4', 'portrait');
        $dompdf->render();
        return (string) $dompdf->output();
    }

    /**
     * @param array<int,int> $hotelIds
     * @return array<int,array{name:string,address:string}>
     */
    private function fetchHotelMap(array $hotelIds): array
    {
        $hotelIds = array_values(array_unique(array_filter($hotelIds, static fn($id) => $id > 0)));
        if ($hotelIds === []) return [];

        global $wpdb;
        $place = implode(',', array_fill(0, count($hotelIds), '%d'));
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, name, address FROM {$wpdb->prefix}vie_hotel WHERE id IN ({$place})",
                ...$hotelIds
            ),
            ARRAY_A
        );
        $map = [];
        foreach ((array) $rows as $r) {
            $map[(int) $r['id']] = [
                'name'    => (string) ($r['name'] ?? ''),
                'address' => (string) ($r['address'] ?? ''),
            ];
        }
        return $map;
    }

    private function renderTemplate(string $template, array $order, array $items, array $cfg): string
    {
        $file = VIE_CHILD_PATH . '/inc/templates/invoice/' . ($template === 'receipt' ? 'receipt.php' : 'tax-invoice.php');
        if (!is_file($file)) {
            throw new \RuntimeException("Template not found: {$file}");
        }

        $ctx = [
            'order'        => $order,
            'items'        => $items,
            'cfg'          => $cfg,
            'money'        => static fn(int|float $n): string => number_format((float) $n, 0, ',', '.') . ' ₫',
            'amountInWords'=> static fn(int $n): string => NumberToText::vnd($n),
            'esc'          => static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ];

        ob_start();
        (static function (string $__file, array $__ctx): void {
            extract($__ctx, EXTR_SKIP);
            include $__file;
        })($file, $ctx);
        return (string) ob_get_clean();
    }
}
