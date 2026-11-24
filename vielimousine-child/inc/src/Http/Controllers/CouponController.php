<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Repository\CouponRepository;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\CouponValidation;

final class CouponController
{
    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo   = Container::get(CouponRepository::class);
        $result = $repo->all($request->get_params());

        return ResponseEnvelope::paginated($result['data'], $result['pagination'], [
            'sort'            => $result['sort'],
            'filters_applied' => $result['filters_applied'],
            'available_sorts' => $repo->availableSorts(),
        ]);
    }

    public static function show(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo = Container::get(CouponRepository::class);
        $row  = $repo->find((int) $request->get_param('id'));

        if ($row === null) {
            return ResponseEnvelope::notFound('Mã giảm giá');
        }

        return ResponseEnvelope::success($row);
    }

    public static function store(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }
        unset($data['created_by']);
        if (isset($data['code']) && is_string($data['code'])) {
            $data['code'] = trim($data['code']);
        }

        $v = Validator::validate($data, CouponValidation::createRules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $clean = $v->validated();
        $cross = CouponValidation::crossValidate($clean);
        if ($cross !== []) {
            return ResponseEnvelope::error($cross, 422);
        }

        $clean['created_by'] = (int) get_current_user_id() ?: null;

        $repo = Container::get(CouponRepository::class);
        $row  = $repo->create($clean);

        return ResponseEnvelope::success($row, [], 201);
    }

    public static function update(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(CouponRepository::class);

        $existing = $repo->find($id);
        if ($existing === null) {
            return ResponseEnvelope::notFound('Mã giảm giá');
        }

        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }
        unset($data['created_by'], $data['used_count']);
        if (isset($data['code']) && is_string($data['code'])) {
            $data['code'] = trim($data['code']);
        }

        $v = Validator::validate($data, CouponValidation::updateRules($id));
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $clean = $v->validated();
        $cross = CouponValidation::crossValidate($clean, $existing);
        if ($cross !== []) {
            return ResponseEnvelope::error($cross, 422);
        }

        $row = $repo->update($id, $clean);

        return ResponseEnvelope::success($row);
    }

    public static function destroy(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(CouponRepository::class);

        if ($repo->find($id) === null) {
            return ResponseEnvelope::notFound('Mã giảm giá');
        }

        if ($repo->countReferences($id) > 0) {
            return ResponseEnvelope::error([
                [
                    'code'    => 'coupon_in_use',
                    'field'   => null,
                    'message' => 'Không thể xóa mã giảm giá đã phát sinh đơn hàng — vui lòng chuyển sang trạng thái Vô hiệu.',
                ],
            ], 409);
        }

        $repo->delete($id);

        return new \WP_REST_Response(null, 204);
    }
}
