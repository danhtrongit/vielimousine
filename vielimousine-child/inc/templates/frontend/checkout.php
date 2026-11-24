<?php
/**
 * Shortcode [vie_checkout]
 *
 * Form đặt phòng public. Prefill room_id / checkin / checkout từ ?room_id=... query.
 */
$today    = function_exists('wp_date') ? wp_date('Y-m-d') : date('Y-m-d');
$tomorrow = function_exists('wp_date') ? wp_date('Y-m-d', time() + 86400) : date('Y-m-d', strtotime('+1 day'));
$roomId   = isset($_GET['room_id'])  ? max(0, (int) $_GET['room_id']) : 0;
$checkin  = isset($_GET['checkin'])  ? sanitize_text_field((string) $_GET['checkin'])  : $today;
$checkout = isset($_GET['checkout']) ? sanitize_text_field((string) $_GET['checkout']) : $tomorrow;
if ($checkin === '') {
    $checkin = $today;
}
if ($checkout === '') {
    $checkout = $tomorrow;
}
$adults      = isset($_GET['adults']) ? max(1, min(20, (int) $_GET['adults'])) : 2;
$bookingType = (isset($_GET['booking_type']) && $_GET['booking_type'] === 'combo') ? 'combo' : 'room';
?>
<div class="vie-public" data-vie-checkout>
  <h1>Đặt phòng</h1>
  <div class="vie-public__checkout-grid">
    <form class="vie-public__form" novalidate>
      <fieldset class="vie-public__fieldset">
        <legend>Thông tin chuyến đi</legend>
        <div class="vie-public__row">
          <div class="vie-public__field">
            <label for="vie-room-id">Mã phòng <span class="required">*</span></label>
            <input id="vie-room-id" class="vie-public__input" type="number" name="room_id" min="1" value="<?php echo $roomId > 0 ? esc_attr((string) $roomId) : ''; ?>" placeholder="Nhập mã phòng" required>
          </div>
          <div class="vie-public__field">
            <label for="vie-booking-type">Loại đặt</label>
            <select id="vie-booking-type" class="vie-public__select" name="booking_type">
              <option value="room"<?php echo $bookingType === 'room' ? ' selected' : ''; ?>>Phòng</option>
              <option value="combo"<?php echo $bookingType === 'combo' ? ' selected' : ''; ?>>Combo (phòng + vé limousine)</option>
            </select>
          </div>
        </div>
        <div class="vie-public__row">
          <div class="vie-public__field">
            <label for="vie-checkin">Nhận phòng <span class="required">*</span></label>
            <input id="vie-checkin" class="vie-public__input" type="date" name="checkin" min="<?php echo esc_attr($today); ?>" value="<?php echo esc_attr($checkin); ?>" required>
          </div>
          <div class="vie-public__field">
            <label for="vie-checkout">Trả phòng <span class="required">*</span></label>
            <input id="vie-checkout" class="vie-public__input" type="date" name="checkout" min="<?php echo esc_attr($tomorrow); ?>" value="<?php echo esc_attr($checkout); ?>" required>
          </div>
        </div>
        <div class="vie-public__row">
          <div class="vie-public__field">
            <label for="vie-adults">Số người lớn <span class="required">*</span></label>
            <input id="vie-adults" class="vie-public__input" type="number" name="adults" min="1" max="20" value="<?php echo esc_attr((string) $adults); ?>" required>
          </div>
          <div class="vie-public__field">
            <label for="vie-child-ages">Tuổi trẻ em (cách nhau dấu phẩy)</label>
            <input id="vie-child-ages" class="vie-public__input" type="text" name="child_ages" placeholder="VD: 3, 8">
          </div>
        </div>
      </fieldset>

      <fieldset class="vie-public__fieldset">
        <legend>Thông tin liên hệ</legend>
        <div class="vie-public__row">
          <div class="vie-public__field">
            <label for="vie-name">Họ và tên <span class="required">*</span></label>
            <input id="vie-name" class="vie-public__input" type="text" name="name" required>
          </div>
          <div class="vie-public__field">
            <label for="vie-phone">Số điện thoại <span class="required">*</span></label>
            <input id="vie-phone" class="vie-public__input" type="tel" name="phone" required>
          </div>
        </div>
        <div class="vie-public__field">
          <label for="vie-email">Email</label>
          <input id="vie-email" class="vie-public__input" type="email" name="email" placeholder="(tùy chọn, dùng để nhận xác nhận)">
        </div>
        <div class="vie-public__field">
          <label for="vie-note">Ghi chú</label>
          <textarea id="vie-note" class="vie-public__textarea" name="customer_note" placeholder="Yêu cầu đặc biệt..."></textarea>
        </div>
      </fieldset>

      <fieldset class="vie-public__fieldset" data-combo-fields<?php echo $bookingType === 'combo' ? '' : ' style="display: none"'; ?>>
        <legend>Thông tin đưa đón</legend>
        <div class="vie-public__field">
          <label for="vie-pickup-address">Điểm đón <span class="required">*</span></label>
          <input
            id="vie-pickup-address"
            class="vie-public__input"
            type="text"
            name="pickup_address"
            placeholder="Địa chỉ đón khách (số nhà, đường, phường, tỉnh/thành)"
            <?php echo $bookingType === 'combo' ? 'required' : 'disabled'; ?>
          >
        </div>
        <div class="vie-public__field" style="margin-top: 0.85rem;">
          <label for="vie-dropoff-address">Điểm trả <span class="required">*</span></label>
          <select
            id="vie-dropoff-address"
            class="vie-public__select"
            name="dropoff_address"
            <?php echo $bookingType === 'combo' ? 'required' : 'disabled'; ?>
          >
            <option value="">Chọn điểm trả</option>
            <option value="131 Nguyễn Thái Bình, Phường Bến Thành, TPHCM">131 Nguyễn Thái Bình, Phường Bến Thành, TPHCM</option>
            <option value="217 Hoàng Hoa Thám, Phường Tân Bình, TPHCM">217 Hoàng Hoa Thám, Phường Tân Bình, TPHCM</option>
          </select>
        </div>
      </fieldset>

      <fieldset class="vie-public__fieldset">
        <legend>Mã giảm giá</legend>
        <div class="vie-public__inline-group">
          <input class="vie-public__input" type="text" name="coupon_code" placeholder="Nhập mã (nếu có)" aria-label="Mã giảm giá">
          <button type="button" class="vie-public__btn" data-coupon-apply>Áp dụng</button>
        </div>
        <div data-coupon-status role="status" aria-live="polite"></div>
      </fieldset>

      <div data-error class="vie-public__error-inline" role="alert" aria-live="assertive" style="display: none"></div>

      <div style="text-align: right;">
        <button type="submit" class="vie-public__btn vie-public__btn--primary">Đặt phòng</button>
      </div>
    </form>

    <aside class="vie-public__summary" data-vie-summary>
      <h2>Tổng quan</h2>
      <div data-summary-lines>
        <p class="vie-public__muted">Nhập đủ thông tin chuyến để xem giá.</p>
      </div>
      <div class="vie-public__total-line">
        <span>Tổng cộng</span>
        <strong data-summary-total>—</strong>
      </div>
      <div data-summary-messages></div>
    </aside>
  </div>
</div>
