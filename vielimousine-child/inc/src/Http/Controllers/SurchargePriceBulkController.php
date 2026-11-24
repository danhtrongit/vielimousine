<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Service\Pricing\SurchargePriceBulkService;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\SurchargePriceBulkValidation;

final class SurchargePriceBulkController
{
    public static function bulk(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) $data = [];

        $v = Validator::validate($data, SurchargePriceBulkValidation::rules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }
        $cross = SurchargePriceBulkValidation::crossValidate($v->validated());
        if ($cross !== []) {
            return ResponseEnvelope::error($cross, 422);
        }

        try {
            $svc    = Container::get(SurchargePriceBulkService::class);
            $result = $svc->bulkUpsert(
                $v->validated()['scope'],
                $v->validated()['values'],
                (int) get_current_user_id(),
            );
            return ResponseEnvelope::success($result);
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] SurchargePriceBulkController::bulk: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'bulk_failed',
                    'field'   => null,
                    'message' => 'Không thể cập nhật giá phụ thu hàng loạt, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }
    }
}
