<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Service\Backup\BackupService;
use Vie\Support\ResponseEnvelope;

final class BackupController
{
    public static function tables(\WP_REST_Request $request): \WP_REST_Response
    {
        return ResponseEnvelope::success(BackupService::listTables());
    }

    public static function export(\WP_REST_Request $request): \WP_REST_Response
    {
        $body   = $request->get_json_params();
        $tables = is_array($body['tables'] ?? null) ? $body['tables'] : [];
        $tables = array_values(array_filter(array_map('strval', $tables), [BackupService::class, 'isAllowed']));
        if ($tables === []) {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'tables', 'message' => 'Chọn ít nhất 1 bảng hợp lệ (vie_*)'],
            ], 422);
        }
        try {
            $sql = BackupService::export($tables);
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] BackupController::export: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'export_failed',
                    'field'   => null,
                    'message' => 'Không thể tạo bản sao lưu lúc này, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }
        return ResponseEnvelope::success([
            'filename' => 'vie-backup-' . gmdate('Ymd-His') . '.sql',
            'sql'      => $sql,
            'tables'   => $tables,
            'bytes'    => strlen($sql),
        ]);
    }

    public static function restore(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params();
        if (($body['confirm'] ?? '') !== 'RESTORE') {
            return ResponseEnvelope::error([
                ['code' => 'confirm_required', 'field' => 'confirm', 'message' => 'Gõ chính xác RESTORE để xác nhận'],
            ], 422);
        }
        $sql = (string) ($body['sql'] ?? '');
        if (trim($sql) === '') {
            return ResponseEnvelope::error([
                ['code' => 'validation_error', 'field' => 'sql', 'message' => 'Thiếu nội dung SQL'],
            ], 422);
        }

        try {
            // Kiểm tra allowlist + dịch prefix nguồn (vd wpte_vie_* -> wp_vie_*) TRƯỚC khi ghi snapshot.
            BackupService::assertAllowedSql($sql);
            $refTables = BackupService::referencedTables($sql);
            if ($refTables === []) {
                return ResponseEnvelope::error([
                    ['code' => 'validation_error', 'field' => 'sql', 'message' => 'Không tìm thấy bảng vie_* hợp lệ nào trong nội dung SQL'],
                ], 422);
            }

            $dir  = BackupService::backupDir(); // tạo thư mục + .htaccess deny-all + index.php
            $snap = $dir . '/auto-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.sql';
            $written = file_put_contents($snap, BackupService::export($refTables));
            if ($written === false) {
                return ResponseEnvelope::error([
                    ['code' => 'snapshot_failed', 'field' => null, 'message' => 'Không thể ghi auto-snapshot trước khi phục hồi — hủy restore'],
                ], 500);
            }

            $res = BackupService::restore($sql);
            $res['snapshot_file'] = str_replace(wp_upload_dir()['basedir'], '', $snap);
            return ResponseEnvelope::success($res);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (
                str_starts_with($msg, 'Bảng ngoài phạm vi cho phép:')
                || str_starts_with($msg, 'Câu lệnh không thuộc danh sách cho phép:')
            ) {
                return ResponseEnvelope::error([
                    ['code' => 'restore_rejected', 'field' => null, 'message' => $msg],
                ], 422);
            }
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] BackupController::restore: %s', $cid, $msg));
            return ResponseEnvelope::error([
                [
                    'code'    => 'restore_failed',
                    'field'   => null,
                    'message' => 'Không thể phục hồi bản sao lưu lúc này, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] BackupController::restore: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'restore_failed',
                    'field'   => null,
                    'message' => 'Không thể phục hồi bản sao lưu lúc này, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }
    }
}
