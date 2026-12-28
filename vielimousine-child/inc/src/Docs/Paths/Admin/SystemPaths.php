<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Admin;

use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Service\Auth\RoleInstaller;

final class SystemPaths implements PathGroup
{
    public static function tag(): array
    {
        return ['system', 'Hệ thống', 'Kiểm tra hoạt động và tài liệu API.'];
    }

    public static function operations(): array
    {
        return [
            Operation::get('/health', 'getHealth', 'Kiểm tra hoạt động', 'Trả phiên bản khi hệ thống đang chạy.')
                ->public()
                ->data(['version' => '2.1.0']),
            Operation::get('/docs/openapi', 'getOpenApiDocument', 'Tài liệu OpenAPI', 'Trả chính tài liệu này theo chuẩn OpenAPI 3.1, không có khung phản hồi chung.')
                ->cap(RoleInstaller::CAP_MANAGE_API)
                ->raw('Tài liệu OpenAPI 3.1', ['type' => 'object', 'additionalProperties' => true], ['openapi' => '3.1.0', 'info' => ['title' => 'Vielimousine API', 'version' => '2.1.0'], 'paths' => new \stdClass()]),
        ];
    }
}
