<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Repository\SurchargeRepository;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\SurchargeValidation;

final class SurchargeController
{
    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo   = Container::get(SurchargeRepository::class);
        $result = $repo->all($request->get_params());

        return ResponseEnvelope::paginated($result['data'], $result['pagination'], [
            'sort'            => $result['sort'],
            'filters_applied' => $result['filters_applied'],
            'available_sorts' => $repo->availableSorts(),
        ]);
    }

    public static function show(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo = Container::get(SurchargeRepository::class);
        $row  = $repo->find((int) $request->get_param('id'));

        if ($row === null) {
            return ResponseEnvelope::notFound('Surcharge');
        }

        return ResponseEnvelope::success($row);
    }

    public static function store(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params();
        $v    = Validator::validate($data, SurchargeValidation::createRules());

        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $repo = Container::get(SurchargeRepository::class);
        $row  = $repo->create($v->validated());

        return ResponseEnvelope::success($row, [], 201);
    }

    public static function update(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(SurchargeRepository::class);

        if ($repo->find($id) === null) {
            return ResponseEnvelope::notFound('Surcharge');
        }

        $data = $request->get_json_params();
        $v    = Validator::validate($data, SurchargeValidation::updateRules($id));

        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $row = $repo->update($id, $v->validated());

        return ResponseEnvelope::success($row);
    }

    public static function destroy(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(SurchargeRepository::class);

        if ($repo->find($id) === null) {
            return ResponseEnvelope::notFound('Surcharge');
        }

        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            $deletedPrices = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}vie_surcharge_price WHERE surcharge_id = %d",
                $id
            ));
            if ($deletedPrices === false) {
                throw new \RuntimeException('Surcharge price DELETE failed: ' . $wpdb->last_error);
            }
            $repo->delete($id);
            $wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] SurchargeController::destroy: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'delete_failed',
                    'field'   => null,
                    'message' => 'Không thể xóa phụ thu lúc này, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }

        return new \WP_REST_Response(null, 204);
    }
}
