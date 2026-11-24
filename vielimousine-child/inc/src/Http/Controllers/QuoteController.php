<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\DTO\QuoteRequest;
use Vie\Http\RateLimiter;
use Vie\Repository\RepositoryException;
use Vie\Service\Pricing\PriceCalculator;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\QuoteValidation;

final class QuoteController
{
    public static function quote(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($denied = RateLimiter::check('quote', 30, 60)) {
            return $denied;
        }

        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }

        $v = Validator::validate($data, QuoteValidation::rules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }

        $cross = QuoteValidation::crossValidate($v->validated());
        if ($cross !== []) {
            return ResponseEnvelope::error($cross, 422);
        }

        try {
            $req       = QuoteRequest::fromArray($v->validated());
            $calc      = Container::get(PriceCalculator::class);
            // checkStock=true: thiếu quỹ phòng → "Liên hệ báo giá" (báo giá hiển thị).
            // enforceActive: khách public không được báo giá phòng/khách sạn tạm ngưng bán;
            // nhân viên có quyền tạo đơn/báo giá vẫn xem được giá để thao tác nội bộ.
            $isStaff   = function_exists('current_user_can')
                && (current_user_can('vie_create_orders') || current_user_can('vie_create_booking_quotes'));
            $breakdown = $calc->quote($req, true, !$isStaff);
            // KHÔNG lộ cost_total (giá vốn) ra response public — chỉ trả bản công khai.
            return ResponseEnvelope::success($breakdown->toPublicArray());
        } catch (RepositoryException $e) {
            return ResponseEnvelope::notFound('Phòng');
        }
    }
}
