<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Email\Fixtures;
use Vie\Email\OrderEmailService;
use Vie\Service\Hotel\HotelSyncService;
use Vie\Service\Settings\EmailSettings;
use Vie\Service\Settings\SepaySettings;
use Vie\Service\Settings\SourceSettings;
use Vie\Support\ResponseEnvelope;

final class SettingsController
{
    // ---------- General ----------

    public static function getGeneral(\WP_REST_Request $request): \WP_REST_Response
    {
        return ResponseEnvelope::success([
            'site_name'            => (string) get_option('blogname'),
            'site_url'             => home_url('/'),
            'admin_email'          => (string) get_option('admin_email'),
            'timezone'             => (string) wp_timezone_string(),
            'currency'             => 'VND',
        ]);
    }

    public static function updateGeneral(\WP_REST_Request $request): \WP_REST_Response
    {
        return ResponseEnvelope::success([
            'message' => 'Cài đặt chung là read-only. Đổi qua trang Tổng quan WordPress.',
        ]);
    }

    // ---------- Email ----------

    public static function getEmail(\WP_REST_Request $request): \WP_REST_Response
    {
        $settings = Container::get(EmailSettings::class);
        return ResponseEnvelope::success([
            'config'         => $settings->all(),
            'template_keys'  => EmailSettings::TEMPLATE_KEYS,
        ]);
    }

    public static function updateEmail(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params();
        if (!is_array($data)) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => null, 'message' => 'Body phải là JSON object'],
            ], 422);
        }
        $settings = Container::get(EmailSettings::class);
        $updated  = $settings->update($data);
        return ResponseEnvelope::success([
            'config' => $updated,
        ]);
    }

    public static function testEmail(\WP_REST_Request $request): \WP_REST_Response
    {
        $type = trim((string) $request->get_param('template'));
        if ($type === '' || !in_array($type, EmailSettings::TEMPLATE_KEYS, true)) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'template', 'message' => 'Template không hợp lệ'],
            ], 422);
        }
        $to = trim((string) $request->get_param('to'));
        if ($to === '' || !is_email($to)) {
            $to = (string) get_option('admin_email');
        }

        $ctx  = Container::get(Fixtures::class)->sampleForTemplate($type);
        $mail = Container::get(OrderEmailService::class);
        $ok   = $mail->sendByType($type, $ctx, $to);

        if (!$ok) {
            return ResponseEnvelope::error([
                ['code' => 'mail_failed', 'field' => null, 'message' => "Không gửi được mail ({$type})"],
            ], 500);
        }
        return ResponseEnvelope::success([
            'sent'     => true,
            'template' => $type,
            'to'       => $to,
        ]);
    }

    // ---------- SePay ----------

    public static function getSepay(\WP_REST_Request $request): \WP_REST_Response
    {
        $s = Container::get(SepaySettings::class);
        return ResponseEnvelope::success([
            'enabled'              => $s->enabled(),
            'merchant_id'          => $s->merchantId(),
            'secret_key_set'       => $s->secretKey() !== '',
            'webhook_secret_set'   => $s->webhookSecret() !== '',
            'webhook_url'          => $s->webhookUrl(),
            'environment'          => $s->isSandbox() ? 'sandbox' : 'production',
            'auto_confirm_on_paid' => $s->autoConfirmOnPaid(),
        ]);
    }

    public static function updateSepay(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params();
        if (!is_array($data)) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => null, 'message' => 'Body phải là JSON object'],
            ], 422);
        }
        $allowed = ['enabled', 'merchant_id', 'secret_key', 'webhook_secret', 'environment', 'auto_confirm_on_paid'];
        $clean = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $data)) continue;
            $val = $data[$key];
            if ($key === 'environment') {
                $clean[$key] = in_array($val, ['sandbox', 'production'], true) ? $val : 'sandbox';
            } elseif (in_array($key, ['enabled', 'auto_confirm_on_paid'], true)) {
                $clean[$key] = (bool) $val;
            } else {
                $clean[$key] = sanitize_text_field((string) $val);
            }
        }
        // Không lưu secret_key nếu rỗng (giữ giá trị cũ)
        foreach (['secret_key', 'webhook_secret'] as $secretField) {
            if (isset($clean[$secretField]) && $clean[$secretField] === '') {
                unset($clean[$secretField]);
            }
        }

        $enabled = array_key_exists('enabled', $clean) ? (bool) $clean['enabled'] : Container::get(SepaySettings::class)->enabled();
        if ($enabled) {
            if (!Container::get(SepaySettings::class)->webhookSecret() && empty($clean['webhook_secret'])) {
                return ResponseEnvelope::error([
                    ['code' => 'webhook_secret_required', 'field' => 'webhook_secret', 'message' => 'Cần thiết lập Webhook HMAC secret trước khi bật SePay.'],
                ], 422);
            }
            if (!Container::get(\Vie\Service\Payment\BankTransferInstructions::class)->isConfigured()) {
                return ResponseEnvelope::error([
                    ['code' => 'bank_account_required', 'field' => 'enabled', 'message' => 'Hãy hoàn thiện thông tin ngân hàng và mã VietQR trước khi bật SePay.'],
                ], 422);
            }
        }

        $s = Container::get(SepaySettings::class);
        $updated = $s->update($clean);
        if (is_wp_error($updated)) {
            return ResponseEnvelope::error([
                ['code' => $updated->get_error_code(), 'field' => 'webhook_secret', 'message' => $updated->get_error_message()],
            ], 422);
        }

        return self::getSepay($request);
    }

    // ---------- Order sources ----------

    public static function getSources(\WP_REST_Request $request): \WP_REST_Response
    {
        $settings = Container::get(SourceSettings::class);
        return ResponseEnvelope::success([
            'sources' => $settings->all(),
        ]);
    }

    public static function updateSources(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params();
        if (!is_array($data) || !isset($data['sources']) || !is_array($data['sources'])) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'sources', 'message' => 'Body phải có mảng sources'],
            ], 422);
        }

        $errors = [];
        $clean  = [];
        $seen   = [];
        foreach (array_values($data['sources']) as $i => $entry) {
            if (!is_array($entry)) {
                $errors[] = ['code' => 'validation_error', 'field' => "sources.{$i}", 'message' => 'Mỗi nguồn phải là object {value, label}'];
                continue;
            }
            $value = sanitize_key((string) ($entry['value'] ?? ''));
            $label = sanitize_text_field((string) ($entry['label'] ?? ''));
            if ($value === '' || strlen($value) > 50) {
                $errors[] = ['code' => 'validation_error', 'field' => "sources.{$i}.value", 'message' => 'Mã nguồn bắt buộc, tối đa 50 ký tự (a-z, 0-9, _, -)'];
                continue;
            }
            if ($label === '') {
                $errors[] = ['code' => 'validation_error', 'field' => "sources.{$i}.label", 'message' => 'Tên hiển thị bắt buộc'];
                continue;
            }
            if (isset($seen[$value])) {
                $errors[] = ['code' => 'validation_error', 'field' => "sources.{$i}.value", 'message' => "Mã nguồn bị trùng: {$value}"];
                continue;
            }
            $seen[$value] = true;
            $clean[] = ['value' => $value, 'label' => $label];
        }
        if ($errors !== []) {
            return ResponseEnvelope::error($errors, 422);
        }
        if ($clean === []) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'sources', 'message' => 'Cần ít nhất một nguồn đơn'],
            ], 422);
        }

        $settings = Container::get(SourceSettings::class);
        return ResponseEnvelope::success([
            'sources' => $settings->update($clean),
        ]);
    }

    // ---------- Hotel sync (Phase 13) ----------

    public static function runHotelSync(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $stats = Container::get(HotelSyncService::class)->backfillAll();
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] SettingsController::runHotelSync: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'sync_failed',
                    'field'   => null,
                    'message' => 'Không thể đồng bộ khách sạn lúc này, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }

        return ResponseEnvelope::success([
            'stats'   => $stats,
            'message' => sprintf(
                'Đã đồng bộ Hotel với WP Posts — tạo %d, cập nhật %d, bỏ qua %d.',
                (int) $stats['created'],
                (int) $stats['updated'],
                (int) $stats['skipped']
            ),
        ]);
    }
}
