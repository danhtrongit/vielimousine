<?php
declare(strict_types=1);

namespace Vie\Email;

use Vie\Container;
use Vie\Repository\BookingQuotePaymentRepository;
use Vie\Repository\BookingQuoteRepository;
use Vie\Service\HookRegistry;
use Vie\Service\Settings\EmailSettings;
use Vie\Support\Money;

/**
 * Queues and sends admin + customer payment confirmation emails when a
 * booking-quote payment is accepted (vie_quote_payment_received).
 */
final class QuoteEmailService
{
    public const QUEUE_HOOK = 'vie_send_quote_email';

    private const DEFAULT_SUBJECTS = EmailSettings::DEFAULT_SUBJECTS;

    public function __construct(
        private readonly MailService $mail,
        private readonly TemplateRenderer $renderer,
        private readonly EmailSettings $settings,
        private readonly BookingQuoteRepository $quoteRepo,
        private readonly BookingQuotePaymentRepository $paymentRepo,
    ) {
    }

    public static function register(): void
    {
        $self = Container::get(self::class);
        add_action(HookRegistry::QUOTE_PAYMENT_RECEIVED, [$self, 'onQuotePaymentReceived'], 20, 3);
        add_action(self::QUEUE_HOOK, [$self, 'dispatchScheduled'], 10, 4);
    }

    public function onQuotePaymentReceived(int $quoteId, ?array $payment, ?array $quote): void
    {
        if ($quoteId <= 0 || !is_array($payment) || !is_array($quote)) {
            return;
        }
        $extra = [
            'receipt_id'     => (int) ($payment['id'] ?? 0),
            'intent_id'      => (int) ($payment['intent_id'] ?? 0),
            'transaction_id' => (string) ($payment['transaction_id'] ?? ''),
            'invoice'        => (string) ($payment['invoice'] ?? ''),
            'purpose'        => (string) ($payment['purpose'] ?? ''),
            'amount'         => (int) ($payment['received_amount'] ?? $payment['amount'] ?? 0),
            'memo'           => (string) ($payment['memo'] ?? $payment['invoice'] ?? ''),
            'paid_at'        => (string) ($payment['paid_at'] ?? ''),
        ];
        EmailQueue::enqueue(self::QUEUE_HOOK, [$quoteId, 'quote_payment_received', $extra, 0]);
    }

    public function dispatchScheduled(int $quoteId, string $event, array $extra, int $attempt): void
    {
        try {
            $quote = $this->quoteRepo->find($quoteId);
            if ($quote === null) {
                return;
            }
            if ($event !== 'quote_payment_received') {
                return;
            }

            $payment = $this->reloadPayment($extra);
            $ctx = $this->buildContext($quote, $payment);

            $outcome = EmailQueue::runAudiences([
                'admin' => fn(): ?bool => $this->sendAudience(
                    'admin_quote_paid',
                    $ctx,
                    $this->settings->adminRecipients(),
                ),
                'customer' => function () use ($quote, $ctx): ?bool {
                    $email = trim((string) ($quote['customer_email'] ?? ''));
                    if (!$this->isValidEmail($email)) {
                        return null;
                    }
                    return $this->sendAudience('quote_paid', $ctx, $email);
                },
            ], $extra);

            if (!$outcome['ok']) {
                EmailQueue::retry(
                    self::QUEUE_HOOK,
                    [$quoteId, $event, $outcome['extra'], $attempt + 1],
                    $attempt,
                );
            }
        } catch (\Throwable) {
            EmailQueue::retry(
                self::QUEUE_HOOK,
                [$quoteId, $event, $extra, $attempt + 1],
                $attempt,
            );
        }
    }

    /**
     * @param string|array<int,string> $to
     */
    public function sendByType(string $type, array $ctx, $to): bool
    {
        if (!$this->settings->isTemplateEnabled($type)) {
            return false;
        }
        $templateFile = str_replace('_', '-', $type);
        $body    = $this->renderer->render($templateFile, $ctx);
        $subject = $this->renderer->renderSubject($type, self::DEFAULT_SUBJECTS[$type] ?? '', $ctx);
        return $this->mail->send($to, $subject, $body, [
            'template' => $templateFile,
            'type'     => $type,
            'order_id' => (int) ($ctx['quote_id'] ?? 0),
        ]);
    }

    /**
     * Build safe email context for quote payments.
     * Deliberately excludes cost_total, profit_total, pricing_snapshot, and internal notes.
     *
     * @return array<string,mixed>
     */
    public function buildContext(array $quote, array $payment): array
    {
        $quoteId    = (int) ($quote['id'] ?? 0);
        $quoteCode  = (string) ($quote['code'] ?? '');
        $quoteTotal = max(0, (int) ($quote['total'] ?? 0));
        $paidTotal  = max(0, (int) ($quote['paid_amount'] ?? 0));
        $remaining  = max(0, $quoteTotal - $paidTotal);
        $justPaid   = max(0, (int) ($payment['received_amount'] ?? $payment['amount'] ?? 0));

        [$hotelName, $roomSummary, $firstCheckin, $firstCheckout] = $this->extractStayInfo($quote);
        $checkin  = trim((string) ($quote['trip_start'] ?? '')) !== '' ? trim((string) $quote['trip_start']) : $firstCheckin;
        $checkout = trim((string) ($quote['trip_end'] ?? '')) !== '' ? trim((string) $quote['trip_end']) : $firstCheckout;

        $stayDates = '—';
        if ($checkin !== '' && $checkout !== '') {
            $stayDates = "{$checkin} → {$checkout}";
        } elseif ($checkin !== '') {
            $stayDates = $checkin;
        } elseif ($checkout !== '') {
            $stayDates = $checkout;
        }

        $paymentStatus = ($quoteTotal > 0 && $paidTotal >= $quoteTotal)
            ? 'Đã thanh toán'
            : ($paidTotal > 0 ? 'Thanh toán một phần' : 'Chờ thanh toán');

        $memo = trim((string) ($payment['memo'] ?? ''));
        if ($memo === '') {
            $memo = trim((string) ($payment['invoice'] ?? ''));
        }

        $publicId  = trim((string) ($quote['public_id'] ?? ''));
        $publicUrl = $publicId !== '' ? home_url('/booking/' . rawurlencode($publicId)) : '';

        return [
            'quote_id'          => $quoteId,
            'quote_code'        => $quoteCode,
            'order_code'        => $quoteCode,
            'quote_title'       => (string) ($quote['title'] ?? ''),
            'customer_name'     => (string) ($quote['customer_name'] ?? ''),
            'customer_phone'    => (string) ($quote['customer_phone'] ?? ''),
            'customer_email'    => (string) ($quote['customer_email'] ?? ''),
            'hotel_name'        => $hotelName,
            'room_summary'      => $roomSummary,
            'checkin'           => $checkin,
            'checkout'          => $checkout,
            'stay_dates'        => $stayDates,
            'payment_amount'    => Money::vnd($justPaid),
            'paid_amount'       => Money::vnd($paidTotal),
            'total'             => Money::vnd($quoteTotal),
            'remaining_amount'  => Money::vnd($remaining),
            'is_fully_paid'     => $quoteTotal > 0 && $paidTotal >= $quoteTotal,
            'payment_status'    => $paymentStatus,
            'payment_purpose'   => $this->labelPurpose((string) ($payment['purpose'] ?? '')),
            'transfer_memo'     => $memo,
            'payment_invoice'   => (string) ($payment['invoice'] ?? ''),
            'transaction_id'    => (string) ($payment['transaction_id'] ?? ''),
            'received_at'       => EmailQueue::formatHcmTime(isset($payment['paid_at']) ? (string) $payment['paid_at'] : null),
            'admin_url'         => home_url('/vie-admin/booking-quotes/' . $quoteId),
            'lookup_url'        => $publicUrl,
            'public_url'        => $publicUrl,
        ];
    }

    /**
     * @param string|array<int,string> $to
     */
    private function sendAudience(string $type, array $ctx, $to): ?bool
    {
        $recipients = is_array($to) ? array_values(array_filter($to)) : ($to !== '' ? [(string) $to] : []);
        if ($recipients === [] || !$this->settings->isTemplateEnabled($type)) {
            return null;
        }
        return $this->sendByType($type, $ctx, $recipients);
    }

    private function reloadPayment(array $extra): array
    {
        $payment = $extra;
        $txId = trim((string) ($extra['transaction_id'] ?? ''));
        if ($txId !== '') {
            try {
                $receipt = $this->paymentRepo->findReceiptByTransaction($txId);
                if (is_array($receipt)) {
                    $payment = array_merge($payment, $receipt);
                }
            } catch (\Throwable) {
                // Fall back to queued payment snapshot if transaction format is synthetic.
            }
        }
        $intentId = (int) ($payment['intent_id'] ?? 0);
        if ($intentId > 0 && empty($payment['purpose'])) {
            try {
                $intent = $this->paymentRepo->find($intentId);
                if (is_array($intent)) {
                    $payment['purpose'] = (string) ($intent['purpose'] ?? '');
                }
            } catch (\Throwable) {
                // Ignore optional purpose lookup failure.
            }
        }
        return $payment;
    }

    /**
     * @return array{0:string,1:string,2:string,3:string}
     */
    private function extractStayInfo(array $quote): array
    {
        $items = $quote['items'] ?? [];
        if (is_string($items) && $items !== '') {
            $decoded = json_decode($items, true);
            $items = is_array($decoded) ? $decoded : [];
        }
        $lines = $quote['lines'] ?? [];
        if (is_string($lines) && $lines !== '') {
            $decoded = json_decode($lines, true);
            $lines = is_array($decoded) ? $decoded : [];
        }

        $hotels = [];
        $rooms  = [];
        $firstCheckin  = '';
        $firstCheckout = '';

        foreach (is_array($items) ? $items : [] as $it) {
            if (!is_array($it)) {
                continue;
            }
            $h = trim((string) ($it['hotel_name'] ?? ''));
            if ($h !== '' && !in_array($h, $hotels, true)) {
                $hotels[] = $h;
            }
            $r = trim((string) ($it['room_name'] ?? ''));
            if ($r !== '' && !in_array($r, $rooms, true)) {
                $rooms[] = $r;
            }
            if ($firstCheckin === '' && !empty($it['checkin'])) {
                $firstCheckin = trim((string) $it['checkin']);
            }
            if ($firstCheckout === '' && !empty($it['checkout'])) {
                $firstCheckout = trim((string) $it['checkout']);
            }
        }

        if ($hotels === []) {
            foreach (is_array($lines) ? $lines : [] as $ln) {
                if (!is_array($ln)) {
                    continue;
                }
                $h = trim((string) ($ln['hotel_name'] ?? ''));
                if ($h !== '' && !in_array($h, $hotels, true)) {
                    $hotels[] = $h;
                }
                $r = trim((string) ($ln['room_name'] ?? ($ln['label'] ?? '')));
                if ($r !== '' && !in_array($r, $rooms, true)) {
                    $rooms[] = $r;
                }
            }
        }

        $hotelName = $hotels !== [] ? implode(', ', $hotels) : trim((string) ($quote['title'] ?? ''));
        $roomSummary = implode(', ', $rooms);

        return [$hotelName, $roomSummary, $firstCheckin, $firstCheckout];
    }

    private function labelPurpose(string $purpose): string
    {
        return match ($purpose) {
            'deposit' => 'Đặt cọc',
            'balance' => 'Thanh toán phần còn lại',
            default   => 'Thanh toán báo giá',
        };
    }

    private function isValidEmail(string $email): bool
    {
        if ($email === '') {
            return false;
        }
        if (function_exists('is_email')) {
            return (bool) is_email($email);
        }
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
