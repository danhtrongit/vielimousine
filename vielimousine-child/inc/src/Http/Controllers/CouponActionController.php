<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Http\RateLimiter;
use Vie\Repository\RoomRepository;
use Vie\Service\Auth\AuthMiddleware;
use Vie\Service\Coupon\CouponService;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\CouponValidateValidation;

final class CouponActionController
{
    public static function validateCoupon(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($denied = RateLimiter::check('coupon_validate', 20, 60)) {
            return $denied;
        }

        if (class_exists(AuthMiddleware::class)) {
            try {
                Container::get(AuthMiddleware::class)->authenticate($request);
            } catch (\Throwable) {
                // Public endpoint: optional JWT authentication for staff in admin wizard.
            }
        }

        $isStaff = function_exists('current_user_can')
            && (current_user_can('vie_create_orders') || current_user_can('vie_manage_coupons'));

        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }

        $v = Validator::validate($data, CouponValidateValidation::rules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }
        $clean = $v->validated();

        $hotelId = isset($clean['hotel_id']) ? (int) $clean['hotel_id'] : null;
        $roomId  = isset($clean['room_id'])  ? (int) $clean['room_id']  : null;
        if ($hotelId === null && $roomId !== null) {
            $room = Container::get(RoomRepository::class)->find($roomId);
            if (is_array($room) && isset($room['hotel_id'])) {
                $hotelId = (int) $room['hotel_id'];
            }
        }

        $svc = Container::get(CouponService::class);
        $result = $svc->validate(
            (string) $clean['code'],
            (int) $clean['order_subtotal'],
            $hotelId,
            $roomId,
            isset($clean['booking_type']) ? (string) $clean['booking_type'] : null,
            isset($clean['user_email'])   ? (string) $clean['user_email']   : null,
            $isStaff,
        );

        if (!$result['valid']) {
            $result['coupon'] = null;
        } elseif (!$isStaff && is_array($result['coupon'])) {
            $result['coupon'] = array_intersect_key(
                $result['coupon'],
                array_flip(['code', 'type', 'value', 'max_discount', 'min_order', 'description'])
            );
        }

        return ResponseEnvelope::success($result);
    }
}
