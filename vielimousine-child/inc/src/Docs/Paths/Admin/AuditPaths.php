<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Admin;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\PathGroup;
use Vie\Repository\ActivityLogRepository;
use Vie\Repository\TokenRepository;

final class AuditPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['audit', 'Nhật ký và phiên', 'Nhật ký hoạt động và các phiên đăng nhập. Không cấp được cho khóa API.'];
    }

    public static function operations(): array
    {
        $cap      = 'vie_view_audit';
        $logs     = new Crud('/activity-log', 'ActivityLog', 'ActivityLogs', 'nhật ký hoạt động', 'Activity Log', 'ActivityLog', Container::get(ActivityLogRepository::class), $cap, $cap);
        $sessions = new Crud('/tokens', 'Session', 'Sessions', 'phiên đăng nhập', 'Token', 'Session', Container::get(TokenRepository::class), $cap, $cap);
        return [
            $logs->list(),
            $logs->show(),
            $sessions->list(),
            $sessions->show(),
            $sessions->delete('Người dùng của phiên này phải đăng nhập lại.', 'Phiên bị thu hồi, access token đã cấp hết hiệu lực theo thời hạn của nó.'),
        ];
    }
}
