<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\Service\Auth\AuthMiddleware;
use Vie\Service\BookingQuote\BookingQuoteException;
use Vie\Service\BookingQuote\BookingQuotePaymentService;
use Vie\Service\BookingQuote\BookingQuoteService;
use Vie\Service\Order\OrderDraftService;
use Vie\Service\Order\OrderException;
use Vie\Support\CostVisibility;
use Vie\Support\ResponseEnvelope;

final class BookingQuoteController
{
    private static bool $routesRegistered = false;

    public static function registerRoutes(): void
    {
        if (self::$routesRegistered || !function_exists('register_rest_route')) {
            return;
        }
        self::$routesRegistered = true;

        $routePath = '/booking-quotes/(?P<id>\\d+)/payment-review/resolve';
        if (function_exists('rest_get_server')) {
            $server = rest_get_server();
            if (is_object($server) && method_exists($server, 'get_routes')) {
                $routes = $server->get_routes();
                if (isset($routes['/' . VIE_API_NAMESPACE . $routePath])) {
                    return;
                }
            }
        }

        register_rest_route(VIE_API_NAMESPACE, $routePath, [
            'methods'             => 'POST',
            'callback'            => [self::class, 'resolvePaymentReview'],
            'permission_callback' => AuthMiddleware::requireCap('vie_create_booking_quotes'),
        ]);
    }
    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $result = self::service()->list($request->get_params());
            return ResponseEnvelope::paginated($result['data'], $result['pagination'], [
                'sort' => $result['sort'],
                'filters_applied' => $result['filters_applied'],
            ]);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    public static function store(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $quote = self::service()->createDraft(self::json($request), (int) get_current_user_id());
            return ResponseEnvelope::success($quote, [], 201);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    public static function show(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $service = self::service();
            $quote = $service->getAdmin((int) $request->get_param('id'), (int) get_current_user_id());
            $view = $service->adminView($quote);
            $view['payments'] = Container::get(BookingQuotePaymentService::class)->history((int) $quote['id']);
            return ResponseEnvelope::success($view);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    public static function update(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $quote = self::service()->updateDraft(
                (int) $request->get_param('id'),
                self::json($request),
                (int) get_current_user_id(),
            );
            return ResponseEnvelope::success($quote);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    public static function publish(\WP_REST_Request $request): \WP_REST_Response
    {
        return self::stateAction($request, 'publish');
    }

    public static function revoke(\WP_REST_Request $request): \WP_REST_Response
    {
        return self::stateAction($request, 'revoke');
    }

    public static function duplicate(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $quote = self::service()->duplicate(
                (int) $request->get_param('id'),
                (int) get_current_user_id(),
            );
            return ResponseEnvelope::success($quote, [], 201);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    /** Create an order draft prefilled from the room selections in a quote. */
    public static function orderDraft(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $quoteId = (int) $request->get_param('id');
            $userId = (int) get_current_user_id();
            $payload = self::service()->orderDraftPayload($quoteId, $userId);
            $draftService = Container::get(OrderDraftService::class);
            $ownerId = (int) ($payload['sales_user_id'] ?? 0) ?: $userId;
            $draft = $draftService->save($payload, $userId, $ownerId);
            return ResponseEnvelope::success(CostVisibility::stripOrder($draft), [], 201);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (OrderException $e) {
            $status = ($e->getCode() >= 400 && $e->getCode() < 600)
                ? (int) $e->getCode()
                : (property_exists($e, 'httpStatus') && is_int($e->httpStatus) ? $e->httpStatus : 409);
            $code = property_exists($e, 'errorCode') && is_string($e->errorCode)
                ? $e->errorCode
                : 'quote_already_converted';
            return ResponseEnvelope::error([[
                'code' => $code,
                'field' => 'booking_quote_id',
                'message' => $e->getMessage(),
            ]], $status);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    /** Resolve a payment_review receipt ('accept' or 'dismiss') on a quote. */
    public static function resolvePaymentReview(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $id = (int) $request->get_param('id');
            $body = self::json($request);
            $rawReceiptId = $body['receipt_id'] ?? null;
            $receiptId = is_int($rawReceiptId)
                ? $rawReceiptId
                : (is_scalar($rawReceiptId) && ctype_digit(trim((string) $rawReceiptId)) ? (int) trim((string) $rawReceiptId) : -1);
            if ($rawReceiptId === null && strtolower(trim((string) ($body['action'] ?? ''))) === 'dismiss') {
                $receiptId = 0;
            }
            $action = is_string($body['action'] ?? null) ? $body['action'] : '';
            $userId = (int) get_current_user_id();

            /** @var BookingQuotePaymentService $paymentService */
            $paymentService = Container::get(BookingQuotePaymentService::class);
            $updatedQuote = $paymentService->resolveReview($id, $receiptId, $action, $userId);
            $view = self::service()->adminView($updatedQuote);
            $view['payments'] = $paymentService->history($id);
            return ResponseEnvelope::success($view);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    private static function stateAction(\WP_REST_Request $request, string $action): \WP_REST_Response
    {
        try {
            $service = self::service();
            $id = (int) $request->get_param('id');
            $userId = (int) get_current_user_id();
            $quote = $action === 'publish'
                ? $service->publish($id, $userId)
                : $service->revoke($id, $userId);
            return ResponseEnvelope::success($quote);
        } catch (BookingQuoteException $e) {
            return self::exception($e);
        } catch (\Throwable $e) {
            return self::internalError($e);
        }
    }

    private static function service(): BookingQuoteService
    {
        /** @var BookingQuoteService */
        return Container::get(BookingQuoteService::class);
    }

    private static function json(\WP_REST_Request $request): array
    {
        $data = $request->get_json_params();
        return is_array($data) ? $data : [];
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
            error_log(sprintf('[vie][cid:%s] BookingQuoteController: %s', $cid, $e->getMessage()));
        }
        return ResponseEnvelope::error([[
            'code' => 'booking_quote_error',
            'field' => null,
            'message' => 'Không thể xử lý báo giá lúc này. Vui lòng thử lại.',
            'meta' => ['correlation_id' => $cid],
        ]], 500);
    }
}
