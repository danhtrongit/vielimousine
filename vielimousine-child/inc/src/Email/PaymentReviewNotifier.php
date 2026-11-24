<?php
declare(strict_types=1);

namespace Vie\Email;

use Vie\Container;
use Vie\Service\HookRegistry;
use Vie\Service\Settings\EmailSettings;
use Vie\Support\Money;

/**
 * Alerts administrators when incoming gateway money cannot be reconciled
 * automatically (vie_payment_needs_review).
 */
final class PaymentReviewNotifier
{
    public const QUEUE_HOOK = 'vie_send_payment_review_email';

    private const DEFAULT_SUBJECTS = EmailSettings::DEFAULT_SUBJECTS;

    public const REASON_LABELS = [
        'amount_mismatch'               => 'Sai số tiền hoặc vượt số tiền còn phải thu',
        'account_mismatch'              => 'Sai số tài khoản nhận tiền',
        'unknown_order'                 => 'Không tìm thấy đơn hàng tương ứng',
        'unknown_invoice'               => 'Không tìm thấy mã thanh toán báo giá',
        'invalid_invoice'               => 'Mã thanh toán báo giá không đúng định dạng',
        'invalid_amount'                => 'Số tiền giao dịch không hợp lệ',
        'unknown_code'                  => 'Nội dung chuyển khoản không có mã đơn/báo giá',
        'order_cancelled_manual_review' => 'Đơn hàng đã hủy — cần xử lý thủ công',
        'quote_revoked'                 => 'Báo giá đã bị thu hồi',
        'quote_expired'                 => 'Báo giá đã hết hạn',
        'quote_unavailable'             => 'Báo giá chưa phát hành hoặc không khả dụng',
        'current_due_mismatch'          => 'Số tiền cần thu của báo giá đã thay đổi',
        'extra_receipt'                 => 'Giao dịch chuyển thêm cho đợt thanh toán đã hoàn tất',
        'existing_review'               => 'Báo giá đang có giao dịch chờ kiểm tra trước đó',
        'currency_mismatch'             => 'Loại tiền tệ không khớp (chỉ hỗ trợ VND)',
        'transaction_reused'            => 'Mã giao dịch cổng thanh toán bị trùng lặp bất thường',
        'payload_changed_on_replay'     => 'Dữ liệu webhook thay đổi khi gửi lại',
        'missing_id'                    => 'Thiếu mã giao dịch từ cổng thanh toán',
        'review_required'               => 'Giao dịch cần kiểm tra thủ công',
    ];

    public function __construct(
        private readonly MailService $mail,
        private readonly TemplateRenderer $renderer,
        private readonly EmailSettings $settings,
    ) {
    }

    public static function register(): void
    {
        $self = Container::get(self::class);
        add_action(HookRegistry::PAYMENT_NEEDS_REVIEW, [$self, 'onPaymentNeedsReview'], 20, 1);
        add_action(self::QUEUE_HOOK, [$self, 'dispatchScheduled'], 10, 2);
    }

    public function onPaymentNeedsReview(array $context): void
    {
        EmailQueue::enqueue(self::QUEUE_HOOK, [$context, 0]);
    }

    public function dispatchScheduled(array $context, int $attempt): void
    {
        try {
            $ctx = $this->buildContext($context);
            $outcome = EmailQueue::runAudiences([
                'admin' => fn(): ?bool => $this->sendAudience(
                    'admin_payment_review',
                    $ctx,
                    $this->settings->adminRecipients(),
                ),
            ], $context);

            if (!$outcome['ok']) {
                EmailQueue::retry(
                    self::QUEUE_HOOK,
                    [$outcome['extra'], $attempt + 1],
                    $attempt,
                );
            }
        } catch (\Throwable) {
            EmailQueue::retry(
                self::QUEUE_HOOK,
                [$context, $attempt + 1],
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
            'order_id' => (int) ($ctx['matched_id'] ?? 0),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    public function buildContext(array $context): array
    {
        $source      = (string) ($context['source'] ?? 'order');
        $reasonCode  = trim((string) ($context['reason'] ?? 'review_required'));
        $amount      = max(0, (int) ($context['amount'] ?? 0));
        $memo        = trim((string) ($context['memo'] ?? ''));
        $reference   = trim((string) ($context['reference_id'] ?? ($context['reference'] ?? '')));
        $txId        = trim((string) ($context['transaction_id'] ?? ''));
        $matchedId   = isset($context['matched_id']) && (int) $context['matched_id'] > 0
            ? (int) $context['matched_id']
            : null;
        $matchedCode = trim((string) ($context['matched_code'] ?? ($context['code'] ?? '')));

        $matchedLabel = 'Chưa khớp đơn hàng / báo giá';
        $matchedUrl   = '';
        if ($matchedId !== null) {
            if ($source === 'quote') {
                $matchedLabel = 'Báo giá ' . ($matchedCode !== '' ? "#{$matchedCode}" : "#{$matchedId}");
                $matchedUrl   = home_url('/vie-admin/booking-quotes/' . $matchedId);
            } else {
                $matchedLabel = 'Đơn hàng ' . ($matchedCode !== '' ? "#{$matchedCode}" : "#{$matchedId}");
                $matchedUrl   = home_url('/vie-admin/orders/' . $matchedId);
            }
        }

        $ledgerUrl = home_url('/vie-admin/payments-ledger');

        return [
            'review_source'       => $source === 'quote' ? 'Báo giá' : 'Đơn hàng / Chuyển khoản',
            'review_reason_code'  => $reasonCode,
            'review_reason'       => self::labelReason($reasonCode),
            'payment_amount'      => Money::vnd($amount),
            'transfer_memo'       => $memo !== '' ? $memo : '—',
            'payment_reference'   => $reference !== '' ? $reference : '—',
            'transaction_id'      => $txId !== '' ? $txId : '—',
            'matched_id'          => $matchedId ?? 0,
            'matched_entity'      => $matchedLabel,
            'matched_url'         => $matchedUrl,
            'received_at'         => EmailQueue::formatHcmTime(isset($context['received_at']) ? (string) $context['received_at'] : null),
            'ledger_url'          => $ledgerUrl,
            'admin_url'           => $ledgerUrl,
        ];
    }

    public static function labelReason(string $reasonCode): string
    {
        if (isset(self::REASON_LABELS[$reasonCode])) {
            return self::REASON_LABELS[$reasonCode];
        }
        return $reasonCode !== ''
            ? 'Cần kiểm tra thủ công (' . $reasonCode . ')'
            : 'Cần kiểm tra thủ công';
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
}
