<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Http\RateLimiter;
use Vie\Service\BookingQuote\BookingQuoteException;
use Vie\Service\BookingQuote\BookingQuotePaymentService;
use Vie\Service\BookingQuote\BookingQuoteService;
use Vie\Service\Order\QuotePaymentOrderSync;
use Vie\Support\ResponseEnvelope;

final class PublicBookingQuoteController
{
    public static function show(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($denied = RateLimiter::check('public_booking_quote_view_15s', 30, 15)) {
            return $denied;
        }

        try {
            $publicId = strtolower(trim((string) $request->get_param('public_id')));
            $view = Container::get(BookingQuoteService::class)->getPublic($publicId);
            if (!array_key_exists('converted_order_code', $view)) {
                $view['converted_order_code'] = QuotePaymentOrderSync::findConvertedOrderCodeByPublicId($publicId);
            }
            return ResponseEnvelope::success($view);
        } catch (BookingQuoteException $e) {
            if ($e->httpStatus === 404) {
                return ResponseEnvelope::notFound('Báo giá');
            }
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    public static function checkout(\WP_REST_Request $request): \WP_REST_Response
    {
        if ($denied = RateLimiter::check('public_booking_quote_checkout_15s', 10, 15)) {
            return $denied;
        }

        $body = $request->get_json_params();
        if (is_array($body) && array_intersect(['amount', 'stage', 'purpose'], array_keys($body)) !== []) {
            return ResponseEnvelope::error([[
                'code' => 'invalid_checkout_request',
                'field' => null,
                'message' => 'Số tiền và đợt thanh toán được hệ thống tự xác định.',
            ]], 422);
        }

        try {
            $result = Container::get(BookingQuotePaymentService::class)->checkout(
                strtolower(trim((string) $request->get_param('public_id')))
            );
            return ResponseEnvelope::success($result);
        } catch (BookingQuoteException $e) {
            if ($e->httpStatus === 404) {
                return ResponseEnvelope::notFound('Báo giá');
            }
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    private static function exception(BookingQuoteException $e): \WP_REST_Response
    {
        return ResponseEnvelope::error([[
            'code' => $e->errorCode,
            'field' => $e->field,
            'message' => $e->getMessage(),
        ]], $e->httpStatus);
    }

    private static function internalError(?\Throwable $e = null): \WP_REST_Response
    {
        $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
        if ($e !== null) {
            error_log(sprintf('[vie][cid:%s] PublicBookingQuoteController: %s', $cid, $e->getMessage()));
        }
        return ResponseEnvelope::error([[
            'code' => 'booking_quote_error',
            'field' => null,
            'message' => 'Không thể xử lý báo giá lúc này. Vui lòng thử lại.',
            'meta' => ['correlation_id' => $cid],
        ]], 500);
    }
}
