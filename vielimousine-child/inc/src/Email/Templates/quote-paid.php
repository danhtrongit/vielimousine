<?php
/** @var array $ctx */
require_once __DIR__ . '/_partials.php';
$isFullyPaid = !empty($ctx['is_fully_paid']);
?>
<h2 style="margin:0 0 12px;color:#007A3D;font-size:18px;">
  <?php echo $isFullyPaid ? 'Đã nhận đủ thanh toán báo giá' : 'Cảm ơn quý khách đã thanh toán'; ?>
</h2>
<p style="margin:0 0 16px;">
  Xin chào <strong><?php echo esc_html((string) ($ctx['customer_name'] ?? 'Quý khách')); ?></strong>,
  Vielimousine xin cảm ơn và xác nhận đã nhận khoản thanh toán
  <strong><?php echo esc_html((string) ($ctx['payment_amount'] ?? '')); ?></strong>
  cho báo giá <strong>#<?php echo esc_html((string) ($ctx['quote_code'] ?? '')); ?></strong>.
</p>
<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:separate;border:1px solid #e5e7eb;border-radius:6px;margin:0 0 12px;">
  <?php if (!empty($ctx['hotel_name'])): ?>
    <tr><td style="padding:6px 12px;color:#6b7280;width:42%;">Khách sạn / Hành trình</td><td style="padding:6px 12px;">
      <?php echo esc_html((string) $ctx['hotel_name']); ?>
      <?php if (!empty($ctx['room_summary'])): ?> — <?php echo esc_html((string) $ctx['room_summary']); ?><?php endif; ?>
    </td></tr>
  <?php endif; ?>
  <?php if (!empty($ctx['stay_dates']) && $ctx['stay_dates'] !== '—'): ?>
    <tr><td style="padding:6px 12px;color:#6b7280;">Ngày lưu trú</td><td style="padding:6px 12px;"><?php echo esc_html((string) $ctx['stay_dates']); ?></td></tr>
  <?php endif; ?>
  <tr><td style="padding:6px 12px;color:#6b7280;">Số tiền vừa thanh toán</td><td style="padding:6px 12px;font-weight:600;color:#007A3D;"><?php echo esc_html((string) ($ctx['payment_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Tổng giá trị báo giá</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['total'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Đã thanh toán lũy kế</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['paid_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Số tiền còn lại</td><td style="padding:6px 12px;font-weight:600;"><?php echo esc_html((string) ($ctx['remaining_amount'] ?? '')); ?></td></tr>
  <tr><td style="padding:6px 12px;color:#6b7280;">Trạng thái</td><td style="padding:6px 12px;"><?php echo esc_html((string) ($ctx['payment_status'] ?? '')); ?></td></tr>
</table>
<?php if (!$isFullyPaid): ?>
  <p style="margin:12px 0;color:#4b5563;">
    Khoản còn lại <strong><?php echo esc_html((string) ($ctx['remaining_amount'] ?? '')); ?></strong> sẽ được thanh toán theo lịch hẹn trên báo giá.
  </p>
<?php endif; ?>
<?php if (!empty($ctx['public_url'])): ?>
  <p style="margin:16px 0;text-align:right;">
    <a href="<?php echo esc_url((string) $ctx['public_url']); ?>" style="display:inline-block;background:#00A651;color:#ffffff;padding:8px 16px;border-radius:6px;text-decoration:none;font-weight:600;font-size:13px;">Xem báo giá trực tuyến →</a>
  </p>
<?php endif; ?>
<p style="margin:16px 0 0;">Chân thành cảm ơn quý khách đã tin tưởng lựa chọn dịch vụ của Vielimousine!</p>
