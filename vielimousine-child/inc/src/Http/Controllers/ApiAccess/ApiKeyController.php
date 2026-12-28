<?php
declare(strict_types=1);

namespace Vie\Http\Controllers\ApiAccess;

use Vie\Container;
use Vie\Service\Auth\ApiKey\ApiKeyService;
use Vie\Service\Auth\ApiKey\ApiScopes;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\ApiKeyValidation;

final class ApiKeyController
{
    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        return ResponseEnvelope::success(Container::get(ApiKeyService::class)->list());
    }

    public static function scopes(\WP_REST_Request $request): \WP_REST_Response
    {
        return ResponseEnvelope::success(ApiScopes::catalog());
    }

    public static function store(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params();
        $data = is_array($data) ? $data : [];
        if (is_string($data['name'] ?? null)) {
            $data['name'] = sanitize_text_field($data['name']);
        }

        $v = Validator::validate($data, ApiKeyValidation::createRules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }
        $clean = $v->validated();
        $cross = ApiKeyValidation::crossValidate($clean);
        if ($cross !== []) {
            return ResponseEnvelope::error($cross, 422);
        }

        $created = Container::get(ApiKeyService::class)->create(
            $clean['name'],
            array_values(array_unique($clean['scopes'])),
            $clean['expires_at'] ?? null,
            (int) get_current_user_id(),
        );
        return ResponseEnvelope::success($created, [], 201);
    }

    public static function revoke(\WP_REST_Request $request): \WP_REST_Response
    {
        $key = Container::get(ApiKeyService::class)
            ->revoke((int) $request->get_param('id'), (int) get_current_user_id());

        return $key === null ? ResponseEnvelope::notFound('Khóa API') : ResponseEnvelope::success($key);
    }
}
