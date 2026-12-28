<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Admin;

use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Service\Settings\EmailSettings;

final class SettingsPaths implements PathGroup
{
    private const CAP = 'vie_manage_settings';

    /** Cấu hình hoá đơn mẫu, cũng xuất hiện trong dữ liệu hoá đơn của đơn hàng. */
    public const INVOICE = [
        'company_name' => 'Công ty Mẫu', 'company_tax_id' => '0000000000', 'company_address' => '01 Đường Mẫu', 'company_phone' => '0900000000', 'company_email' => 'lienhe@example.com',
        'bank_name' => 'Ngân hàng Mẫu', 'bank_code' => 'NHM', 'bank_account' => '0000000000', 'bank_holder' => 'CONG TY MAU', 'logo_url' => '',
        'invoice_prefix' => 'HD', 'invoice_format' => '{prefix}-{year}-{seq:5}', 'next_seq' => 2, 'reset_yearly' => true, 'last_seq_year' => 2027, 'vat_rate' => 8.0, 'footer_note' => 'Cảm ơn Quý khách!',
    ];

    public static function tag(): array
    {
        return ['settings', 'Cài đặt', 'Cấu hình email, thanh toán, hoá đơn, nguồn đơn và đồng bộ khách sạn. Không cấp được cho khóa API.'];
    }

    public static function operations(): array
    {
        return [...self::general(), ...self::email(), ...self::payment(), ...self::invoice(), ...self::sources()];
    }

    private static function general(): array
    {
        return [
            Operation::get('/settings/general', 'getGeneralSettings', 'Cài đặt chung', 'Thông tin cơ bản của website, chỉ đọc.')
                ->cap(self::CAP)
                ->data(['site_name' => 'Vielimousine', 'site_url' => 'https://example.com/', 'admin_email' => 'quantri@example.com', 'timezone' => 'Asia/Ho_Chi_Minh', 'currency' => 'VND']),
            Operation::put('/settings/general', 'updateGeneralSettings', 'Sửa cài đặt chung', 'Không thay đổi gì: cài đặt chung chỉ sửa được trong trang quản trị WordPress. Trả về thông báo hướng dẫn.')
                ->cap(self::CAP)
                ->data(['message' => 'Cài đặt chung là read-only. Đổi qua trang Tổng quan WordPress.']),
        ];
    }

    private static function email(): array
    {
        $template = ['enabled' => true, 'subject' => '', 'body' => ''];
        $config   = [
            'from_name' => 'Công ty Mẫu', 'from_email' => 'lienhe@example.com', 'reply_to' => '', 'logo_url' => '', 'admin_recipients' => ['quantri@example.com'],
            'templates' => array_fill_keys(EmailSettings::TEMPLATE_KEYS, $template),
        ];
        $rules = [
            'from_name'        => 'string',
            'from_email'       => 'email',
            'reply_to'         => 'string',
            'logo_url'         => 'string',
            'admin_recipients' => 'list:email',
        ];
        foreach (EmailSettings::TEMPLATE_KEYS as $key) {
            $rules += ["templates.{$key}.enabled" => 'bool', "templates.{$key}.subject" => 'string', "templates.{$key}.body" => 'string'];
        }
        return [
            Operation::get('/settings/email', 'getEmailSettings', 'Cài đặt email', 'Người gửi, người nhận thông báo và cấu hình từng mẫu email.')
                ->cap(self::CAP)
                ->data(['config' => $config, 'template_keys' => EmailSettings::TEMPLATE_KEYS]),
            Operation::put('/settings/email', 'updateEmailSettings', 'Sửa cài đặt email', 'Chỉ các trường được gửi mới thay đổi. Mẫu email được gửi sẽ thay toàn bộ cấu hình của mẫu đó.')
                ->cap(self::CAP)
                ->body($rules, ['from_name' => 'Công ty Mẫu', 'admin_recipients' => ['quantri@example.com']])
                ->data(['config' => $config])
                ->fails(422, 'validation_error', 'Body phải là JSON object'),
            Operation::post('/settings/email/test', 'sendTestEmail', 'Gửi email thử', 'Gửi một mẫu email với dữ liệu giả. Bỏ trống to để gửi tới email quản trị.')
                ->cap(self::CAP)
                ->body(['template' => 'required|string|in:' . implode(',', EmailSettings::TEMPLATE_KEYS), 'to' => 'email'], ['template' => 'pending_payment', 'to' => 'quantri@example.com'])
                ->data(['sent' => true, 'template' => 'pending_payment', 'to' => 'quantri@example.com'])
                ->danger('Gửi email thật tới địa chỉ đã nhập.')
                ->fails(422, 'validation_error', 'Template không hợp lệ', 'template')
                ->fails(500, 'mail_failed', 'Không gửi được mail (pending_payment)'),
        ];
    }

    private static function payment(): array
    {
        $config = [
            'enabled' => true, 'merchant_id' => 'MAU001', 'secret_key_set' => true, 'webhook_secret_set' => true,
            'webhook_url' => 'https://example.com/wp-json/vie/v1/payments/sepay/webhook', 'environment' => 'sandbox', 'auto_confirm_on_paid' => true,
        ];
        return [
            Operation::get('/settings/sepay', 'getSepaySettings', 'Cài đặt SePay', 'Khóa bí mật không bao giờ được trả về, chỉ cho biết đã có hay chưa.')
                ->cap(self::CAP)
                ->data($config),
            Operation::put('/settings/sepay', 'updateSepaySettings', 'Sửa cài đặt SePay', 'Chỉ các trường được gửi mới thay đổi. Khóa bỏ trống được giữ nguyên.')
                ->cap(self::CAP)
                ->body([
                    'enabled' => 'bool', 'merchant_id' => 'string', 'secret_key' => 'string', 'webhook_secret' => 'string|min:16|max:255',
                    'environment' => 'string|in:sandbox,production', 'auto_confirm_on_paid' => 'bool',
                ], ['enabled' => true, 'environment' => 'sandbox', 'auto_confirm_on_paid' => true])
                ->data($config)
                ->danger('Cấu hình sai sẽ làm hệ thống ngừng ghi nhận thanh toán tự động.')
                ->fails(422, 'webhook_secret_required', 'Cần thiết lập Webhook HMAC secret trước khi bật SePay.', 'webhook_secret')
                ->fails(422, 'invalid_webhook_secret', 'Webhook secret phải dài từ 16 đến 255 ký tự.', 'webhook_secret')
                ->fails(422, 'bank_account_required', 'Hãy hoàn thiện thông tin ngân hàng và mã VietQR trước khi bật SePay.', 'enabled'),
        ];
    }

    private static function invoice(): array
    {
        $config = self::INVOICE;
        $rules = [
            ...array_fill_keys(['company_name', 'company_tax_id', 'company_address', 'company_phone', 'company_email', 'bank_name', 'bank_code', 'bank_account', 'bank_holder', 'logo_url', 'invoice_prefix', 'invoice_format', 'footer_note'], 'string'),
            'next_seq'     => 'int|min:1',
            'reset_yearly' => 'bool',
            'vat_rate'     => 'float|min:0|max:100',
        ];
        return [
            Operation::get('/settings/invoice', 'getInvoiceSettings', 'Cài đặt hoá đơn', 'Thông tin công ty, tài khoản nhận tiền và cách đánh số hoá đơn.')
                ->cap(self::CAP)
                ->data(['config' => $config]),
            Operation::put('/settings/invoice', 'updateInvoiceSettings', 'Sửa cài đặt hoá đơn', 'Chỉ các trường được gửi mới thay đổi.')
                ->cap(self::CAP)
                ->body($rules, ['company_name' => 'Công ty Mẫu', 'bank_code' => 'NHM', 'bank_account' => '0000000000', 'vat_rate' => 8])
                ->data(['config' => $config])
                ->danger('Tài khoản nhận tiền ở đây được dùng cho mã QR gửi khách. next_seq sai có thể làm trùng số hoá đơn.')
                ->fails(422, 'invalid_bank_account', 'Số tài khoản phải gồm 6–20 chữ số.', 'bank_account')
                ->fails(422, 'invalid_bank_code', 'Mã ngân hàng không hợp lệ.', 'bank_code'),
        ];
    }

    private static function sources(): array
    {
        $sources = ['sources' => [['value' => 'website', 'label' => 'Website'], ['value' => 'phone', 'label' => 'Điện thoại']]];
        return [
            Operation::get('/settings/order-sources', 'getOrderSources', 'Danh sách nguồn đơn', 'Các giá trị dùng cho trường source của đơn hàng. Chỉ cần đăng nhập.')
                ->data($sources),
            Operation::put('/settings/order-sources', 'updateOrderSources', 'Sửa danh sách nguồn đơn', 'Thay toàn bộ danh sách bằng danh sách gửi lên. Mã nguồn chỉ gồm a-z, 0-9, _ và -, tối đa 50 ký tự, không trùng.')
                ->cap(self::CAP)
                ->body(['sources' => 'required|array|min_items:1', 'sources.*.value' => 'required|string|max:50', 'sources.*.label' => 'required|string'], $sources)
                ->data($sources)
                ->fails(422, 'validation_error', 'Tên hiển thị bắt buộc', 'sources.0.label'),
            Operation::post('/settings/hotel-sync/run', 'runHotelSync', 'Đồng bộ khách sạn', 'Đồng bộ mọi khách sạn với bài viết trên website. Không cần nội dung gửi lên.')
                ->cap(self::CAP)
                ->data(['stats' => ['created' => 0, 'updated' => 3, 'skipped' => 9], 'message' => 'Đã đồng bộ Hotel với WP Posts — tạo 0, cập nhật 3, bỏ qua 9.'], 200, Schema::infer(['stats' => ['created' => 0, 'updated' => 3, 'skipped' => 9], 'message' => '']))
                ->danger('Có thể ghi đè nội dung khách sạn trên diện rộng.')
                ->fails(500, 'sync_failed', 'Không thể đồng bộ khách sạn lúc này, vui lòng thử lại.'),
        ];
    }
}
