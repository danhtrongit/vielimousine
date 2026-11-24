<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Service\Coupon\CouponBulkException;
use Vie\Service\Coupon\CouponBulkService;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\CouponBulkValidation;

final class CouponBulkController
{
    public static function generate(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }

        $v = Validator::validate($data, CouponBulkValidation::rules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $clean = $v->validated();
        $cross = CouponBulkValidation::crossValidate($clean);
        if ($cross !== []) {
            return ResponseEnvelope::error($cross, 422);
        }

        try {
            $svc    = Container::get(CouponBulkService::class);
            $result = $svc->generateBatch($clean, (int) get_current_user_id());

            return ResponseEnvelope::success($result, [], 201);
        } catch (CouponBulkException $e) {
            $msg = $e->getMessage();
            // CouponBulkService::insertBatch wraps raw DB errors with "Tạo mã hàng loạt thất bại: <sql>".
            // Never expose raw SQL errors; keep only safe Vietnamese domain messages (e.g. code exhaustion).
            if (str_starts_with($msg, 'Tạo mã hàng loạt thất bại:')) {
                $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
                error_log(sprintf('[vie][cid:%s] CouponBulkController::generate: %s', $cid, $msg));
                if (stripos($msg, 'Duplicate entry') !== false || stripos($msg, 'UNIQUE') !== false) {
                    return ResponseEnvelope::error([
                        [
                            'code'    => 'duplicate_entry',
                            'field'   => null,
                            'message' => 'Một số mã giảm giá vừa sinh bị trùng lặp, vui lòng thử lại.',
                            'meta'    => ['correlation_id' => $cid],
                        ],
                    ], 409);
                }
                return ResponseEnvelope::error([
                    [
                        'code'    => 'bulk_generate_failed',
                        'field'   => null,
                        'message' => 'Không thể tạo mã giảm giá hàng loạt, vui lòng thử lại.',
                        'meta'    => ['correlation_id' => $cid],
                    ],
                ], 500);
            }
            return ResponseEnvelope::error([
                ['code' => 'bulk_generate_failed', 'field' => null, 'message' => $msg],
            ], 422);
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] CouponBulkController::generate: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'bulk_generate_failed',
                    'field'   => null,
                    'message' => 'Không thể tạo mã giảm giá hàng loạt, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }
    }
}
