<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Admin;

use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;

final class BackupPaths implements PathGroup
{
    private const CAP = 'vie_manage_backup';

    public static function tag(): array
    {
        return ['backup', 'Sao lưu', 'Xuất và phục hồi dữ liệu. Không cấp được cho khóa API.'];
    }

    public static function operations(): array
    {
        $result = [
            'tables_restored' => ['wp_vie_hotel'], 'statements' => 12, 'errors' => [], 'schema_upgraded' => true, 'snapshot_file' => '/vie-backups/auto-20270301-093000-0123456789abcdef.sql',
        ];
        $schema = Schema::infer($result);
        $schema['properties']['errors']['items'] = ['type' => 'string'];

        return [
            Operation::get('/backup/tables', 'listBackupTables', 'Các bảng có thể sao lưu', 'Tên bảng, số dòng và dung lượng.')
                ->cap(self::CAP)
                ->data([['name' => 'wp_vie_hotel', 'rows' => 41, 'size_mb' => 0.08]]),
            Operation::post('/backup/export', 'exportBackup', 'Xuất bản sao lưu', 'Trả nội dung SQL của các bảng đã chọn trong trường sql. Tên bảng lấy từ GET /backup/tables.')
                ->cap(self::CAP)
                ->body(['tables' => 'required|array|min_items:1'], ['tables' => ['wp_vie_hotel']])
                ->data(['filename' => 'vie-backup-20270301-093000.sql', 'sql' => '-- nội dung SQL', 'tables' => ['wp_vie_hotel'], 'bytes' => 15])
                ->danger('Bản sao lưu chứa toàn bộ dữ liệu, gồm thông tin cá nhân của khách. Lưu ở nơi an toàn.')
                ->fails(422, 'validation_error', 'Chọn ít nhất 1 bảng hợp lệ (vie_*)', 'tables')
                ->fails(500, 'export_failed', 'Không thể tạo bản sao lưu lúc này, vui lòng thử lại.'),
            Operation::post('/backup/restore', 'restoreBackup', 'Phục hồi dữ liệu', 'Chạy nội dung SQL đã xuất. Hệ thống tự lưu một bản trước khi phục hồi.')
                ->cap(self::CAP)
                ->body(['sql' => 'required|string', 'confirm' => 'required|string|in:RESTORE'], ['sql' => '-- nội dung SQL', 'confirm' => 'RESTORE'])
                ->data($result, 200, $schema)
                ->danger('Ghi đè toàn bộ dữ liệu của các bảng trong bản sao lưu. Dữ liệu phát sinh sau thời điểm sao lưu sẽ mất. Khóa API đã thu hồi sau thời điểm đó có thể hoạt động trở lại.')
                ->fails(422, 'confirm_required', 'Gõ chính xác RESTORE để xác nhận', 'confirm')
                ->fails(422, 'validation_error', 'Thiếu nội dung SQL', 'sql')
                ->fails(422, 'restore_rejected', 'Nội dung SQL chứa câu lệnh không được phép')
                ->fails(500, 'snapshot_failed', 'Không thể ghi auto-snapshot trước khi phục hồi — hủy restore')
                ->fails(500, 'restore_failed', 'Không thể phục hồi bản sao lưu lúc này, vui lòng thử lại.'),
        ];
    }
}
