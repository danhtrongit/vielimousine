<?php
declare(strict_types=1);

namespace Vie\Validation\Schemas;

use Vie\Service\Auth\ApiKey\ApiScopes;

final class ApiKeyValidation
{
    public static function createRules(): array
    {
        return [
            'name'       => 'required|string|max:100',
            'scopes'     => 'required|array|min_items:1',
            'scopes.*'   => 'required|string|in:' . implode(',', ApiScopes::keys()),
            'expires_at' => 'nullable|date',
        ];
    }

    /** @return array<int,array{code:string,field:string,message:string}> */
    public static function crossValidate(array $data): array
    {
        $errors = [];
        if (trim((string) ($data['name'] ?? '')) === '') {
            $errors[] = ['code' => 'validation_error', 'field' => 'name', 'message' => 'Vui lòng nhập tên khóa'];
        }
        if (!empty($data['expires_at']) && $data['expires_at'] < wp_date('Y-m-d')) {
            $errors[] = ['code' => 'validation_error', 'field' => 'expires_at', 'message' => 'Ngày hết hạn không được ở quá khứ'];
        }
        return $errors;
    }
}
