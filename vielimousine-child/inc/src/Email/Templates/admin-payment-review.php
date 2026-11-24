<?php
/** @var array $ctx */
require_once __DIR__ . '/_partials.php';
?>
<h2 style="margin:0 0 12px;color:#b91c1c;font-size:18px;">Cần kiểm tra giao dịch tiền vào</h2>
<p style="margin:0 0 12px;color:#4b5563;">
  Hệ thống vừa ghi nhận một khoản chuyển khoản chưa thể tự động đối soát hoàn tất. Vui lòng kiểm tra và xử lý thủ công.
</p>
<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:separate;border:1px solid #e5e7eb;border-radius:6px;margin:0 0 12px;">
  <tr><td style="padding:6px 12px;color:#6b7280;width:38%;">Lý do cần kiểm tra</td><td style="padding:6px 12px;font-weight:600;color:#b91c1c;"><?php echo esc_html((string) ($ctx['review_reason'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Phân loại nguồn</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['review_source'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Số tiền nhận</td><td style="padding:6px 12px;font-weight:600;color:#007A3D;"><?php echo esc_html((string) ($ctx['payment_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Nội dung chuyển khoản</td><td style="padding:6px 12px;"><code style="font-family:Consolas,monospace;background:#f3f4f6;padding:2px 6px;border-radius:3px;"><?php echo esc_html((string) ($ctx['transfer_memo'] ?? '—')); ?></code></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Mã tham chiếu</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['payment_reference'] ?? '—')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Mã giao dịch cổng</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['transaction_id'] ?? '—')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Đơn / Báo giá khớp</td><td style="padding:6px 12px;">
    <?php if (!empty($ctx['matched_url'])): ?>
      <a href="<?php echo esc_url((string) $ctx['matched_url']); ?>" style="color:#007A3D;font-weight:600;text-decoration:none;"><?php echo esc_html((string) ($ctx['matched_entity'] ?? '')); ?></a>
    <?php else: ?>
      <?php echo esc_html((string) ($ctx['matched_entity'] ?? 'Chưa khớp đơn hàng / báo giá')); ?>
    <?php endif; ?>
  </td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Thời gian nhận (GMT+7)</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['received_at'] ?? '')); ?></td></tr>
</table>
<?php if (!empty($ctx['ledger_url'])): ?>
  <p style="margin:16px 0;text-align:right;">
    <a href="<?php echo esc_url((string) $ctx['ledger_url']); ?>" style="display:inline-block;background:#00A651;color:#ffffff;padding:8px 16px;border-radius:6px;text-decoration:none;font-weight:600;font-size:13px;">Mở Sổ thanh toán →</a>
  </p>
<?php endif; ?>
