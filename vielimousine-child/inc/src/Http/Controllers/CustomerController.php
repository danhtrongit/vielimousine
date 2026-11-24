<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Repository\CustomerRepository;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\CustomerValidation;

final class CustomerController
{
    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo   = Container::get(CustomerRepository::class);
        $result = $repo->all($request->get_params());

        return ResponseEnvelope::paginated($result['data'], $result['pagination'], [
            'sort'            => $result['sort'],
            'filters_applied' => $result['filters_applied'],
            'available_sorts' => $repo->availableSorts(),
        ]);
    }

    public static function show(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(CustomerRepository::class);
        $row  = $repo->find($id);

        if ($row === null) {
            return ResponseEnvelope::notFound('Customer');
        }

        // Recompute booking_count để luôn chính xác (tránh counter drift)
        $repo->recomputeBookingCount($id);
        $row = $repo->find($id);

        return ResponseEnvelope::success($row);
    }

    public static function store(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = self::normalizePhoneInput($request->get_json_params() ?? []);
        $v    = Validator::validate($data, CustomerValidation::createRules());

        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $repo = Container::get(CustomerRepository::class);
        $row  = $repo->create($v->validated());

        return ResponseEnvelope::success($row, [], 201);
    }

    public static function update(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(CustomerRepository::class);

        if ($repo->find($id) === null) {
            return ResponseEnvelope::notFound('Customer');
        }

        $data = self::normalizePhoneInput($request->get_json_params() ?? []);
        $v    = Validator::validate($data, CustomerValidation::updateRules($id));

        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $row = $repo->update($id, $v->validated());

        return ResponseEnvelope::success($row);
    }

    public static function destroy(\WP_REST_Request $request): \WP_REST_Response
    {
        $id   = (int) $request->get_param('id');
        $repo = Container::get(CustomerRepository::class);

        if ($repo->find($id) === null) {
            return ResponseEnvelope::notFound('Customer');
        }

        if ($repo->countOrders($id) > 0) {
            return ResponseEnvelope::error([
                ['code' => 'customer_in_use', 'field' => null, 'message' => 'Không thể xóa khách hàng đã có đơn hàng'],
            ], 409);
        }

        $repo->delete($id);

        return new \WP_REST_Response(null, 204);
    }

    private static function normalizePhoneInput(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        if (isset($data['phone']) && is_string($data['phone'])) {
            $trimmed = trim($data['phone']);
            if ($trimmed !== '' && preg_match('/^[0-9+\-\s().]+$/', $trimmed) === 1) {
                $normalized    = CustomerRepository::normalizePhone($trimmed);
                $data['phone'] = $normalized !== '' ? $normalized : '!';
            }
        }
        return $data;
    }
}
