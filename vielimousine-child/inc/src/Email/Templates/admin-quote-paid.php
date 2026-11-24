<?php
/** @var array $ctx */
require_once __DIR__ . '/_partials.php';
?>
<h2 style="margin:0 0 12px;color:#111827;font-size:18px;">Đã thu tiền báo giá — #<?php echo esc_html((string) ($ctx['quote_code'] ?? '')); ?></h2>
<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:separate;border:1px solid #e5e7eb;border-radius:6px;margin:0 0 12px;">
  <tr><td style="padding:6px 12px;color:#6b7280;width:38%;">Mã báo giá</td><td style="padding:6px 12px;"><strong>#<?php echo esc_html((string) ($ctx['quote_code'] ?? '')); ?></strong></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Khách hàng</td><td style="padding:6px 12px;">
    <?php echo esc_html((string) ($ctx['customer_name'] ?? '')); ?>
    <?php if (!empty($ctx['customer_phone'])): ?> — <?php echo esc_html((string) $ctx['customer_phone']); ?><?php endif; ?>
    <?php if (!empty($ctx['customer_email'])): ?> — <?php echo esc_html((string) $ctx['customer_email']); ?><?php endif; ?>
  </td></tr>
  <?php if (!empty($ctx['hotel_name'])): ?>
    <tr><td style="padding:6px 12px;color:#6b7280;">Khách sạn / Dịch vụ</td><td style="padding:6px 12px;">
      <?php echo esc_html((string) $ctx['hotel_name']); ?>
      <?php if (!empty($ctx['room_summary'])): ?> (<?php echo esc_html((string) $ctx['room_summary']); ?>)<?php endif; ?>
    </td></tr>
  <?php endif; ?>
  <tr><td style="padding:6px 12px;color:#6b7280;">Ngày lưu trú</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['stay_dates'] ?? '—')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Số tiền vừa thu</td><td style="padding:6px 12px;font-weight:600;color:#007A3D;"><?php echo esc_html((string) ($ctx['payment_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Đã thu lũy kế</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['paid_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Tổng báo giá</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['total'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Còn lại</td><td style="padding:6px 12px;font-weight:600;"><?php echo esc_html((string) ($ctx['remaining_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Trạng thái thanh toán</td><td style="padding:6px 12px;font-weight:600;"><?php echo esc_html((string) ($ctx['payment_status'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Nội dung chuyển khoản</td><td style="padding:6px 12px;"><code style="font-family:Consolas,monospace;background:#f3f4f6;padding:2px 6px;border-radius:3px;"><?php echo esc_html((string) ($ctx['transfer_memo'] ?? '—')); ?></code></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Thời gian nhận (GMT+7)</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['received_at'] ?? '')); ?></td></tr>
</table>
<?php if (!empty($ctx['admin_url'])): ?>
  <p style="margin:16px 0;text-align:right;">
    <a href="<?php echo esc_url((string) $ctx['admin_url']); ?>" style="display:inline-block;background:#00A651;color:#ffffff;padding:8px 16px;border-radius:6px;text-decoration:none;font-weight:600;font-size:13px;">Xem chi tiết báo giá →</a>
  </p>
<?php endif; ?>
