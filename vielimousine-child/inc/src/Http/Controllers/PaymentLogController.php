<?php
declare(strict_types=1);

namespace Vie\Http\Controllers;

use Vie\Container;
use Vie\DTO\PaymentRequest;
use Vie\Repository\PaymentLogRepository;
use Vie\Service\Payment\IdempotencyConflictException;
use Vie\Service\Payment\PaymentException;
use Vie\Service\Payment\PaymentService;
use Vie\Support\ResponseEnvelope;
use Vie\Support\Validator;
use Vie\Validation\Schemas\PaymentEntryValidation;

final class PaymentLogController
{
    public static function index(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo   = Container::get(PaymentLogRepository::class);
        $params = $request->get_params();

        if (is_array($params)) {
            if (array_key_exists('hotel_ids', $params)) {
                $parsedHotels = PaymentLogRepository::parseHotelIds($params['hotel_ids']);
                if (!$parsedHotels['valid']) {
                    return ResponseEnvelope::error([
                        [
                            'code'    => 'validation_error',
                            'field'   => 'hotel_ids',
                            'message' => 'hotel_ids phải là danh sách số nguyên dương cách nhau bởi dấu phẩy',
                        ],
                    ], 422);
                }
            }
            foreach (['paid_at_from' => false, 'paid_from' => false, 'paid_at_to' => true, 'paid_to' => true] as $dateKey => $isEnd) {
                if (array_key_exists($dateKey, $params)) {
                    $parsedDate = PaymentLogRepository::parseDateBound($params[$dateKey], $isEnd);
                    if (!$parsedDate['valid']) {
                        return ResponseEnvelope::error([
                            [
                                'code'    => 'validation_error',
                                'field'   => $dateKey,
                                'message' => "{$dateKey} phải đúng định dạng YYYY-MM-DD hoặc YYYY-MM-DD HH:MM:SS",
                            ],
                        ], 422);
                    }
                }
            }
        }

        try {
            // Cache pull báo cáo/bulk (per_page > 100); danh sách tương tác (<=100) luôn tươi.
            $result = ((int) ($params['per_page'] ?? 0) > 100)
                ? \Vie\Support\QueryCache::remember(
                    'payments_index|' . get_current_user_id() . '|' . wp_json_encode($params),
                    \Vie\Support\QueryCache::TTL,
                    static fn() => $repo->all($params)
                )
                : $repo->all($params);
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] PaymentLogController::index: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'payment_query_failed',
                    'field'   => null,
                    'message' => 'Không thể tải danh sách giao dịch thanh toán, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }

        return ResponseEnvelope::paginated($result['data'], $result['pagination'], [
            'sort'            => $result['sort'],
            'filters_applied' => $result['filters_applied'],
            'available_sorts' => $repo->availableSorts(),
        ]);
    }

    public static function show(\WP_REST_Request $request): \WP_REST_Response
    {
        $repo = Container::get(PaymentLogRepository::class);
        $row  = $repo->find((int) $request->get_param('id'));

        if ($row === null) {
            return ResponseEnvelope::notFound('Payment');
        }

        return ResponseEnvelope::success($row);
    }

    public static function store(\WP_REST_Request $request): \WP_REST_Response
    {
        $data = $request->get_json_params() ?? [];
        if (!is_array($data)) {
            $data = [];
        }

        $v = Validator::validate($data, PaymentEntryValidation::rules());
        if ($v->fails()) {
            return ResponseEnvelope::error($v->errors(), 422);
        }
        $clean = $v->validated();

        $normalizedPaidAt = PaymentEntryValidation::normalizePaidAt($clean['paid_at'] ?? null);
        if ($normalizedPaidAt === null) {
            return ResponseEnvelope::error([
                [
                    'code'    => 'validation_error',
                    'field'   => 'paid_at',
                    'message' => 'paid_at không đúng định dạng ngày giờ hợp lệ',
                ],
            ], 422);
        }
        $clean['paid_at'] = $normalizedPaidAt;

        $actorId = (int) get_current_user_id();
        $clean['created_by'] = $actorId > 0 ? $actorId : null;

        try {
            $req     = PaymentRequest::fromArray($clean, (int) $clean['order_id']);
            $service = Container::get(PaymentService::class);
            $result  = $service->manualEntry($req);
            return ResponseEnvelope::success($result, [], 201);
        } catch (IdempotencyConflictException $e) {
            return ResponseEnvelope::error([
                [
                    'code'    => 'duplicate_transaction',
                    'field'   => 'transaction_id',
                    'message' => $e->getMessage(),
                    'meta'    => ['existing_payment_log_id' => $e->existingPaymentLogId],
                ],
            ], 409);
        } catch (PaymentException $e) {
            if ($e->getPrevious() !== null) {
                $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
                error_log(sprintf('[vie][cid:%s] PaymentLogController::store: %s', $cid, $e->getPrevious()->getMessage()));
                return ResponseEnvelope::error([
                    [
                        'code'    => 'payment_error',
                        'field'   => null,
                        'message' => 'Không thể ghi nhận giao dịch thanh toán, vui lòng thử lại.',
                        'meta'    => ['correlation_id' => $cid],
                    ],
                ], 500);
            }
            return ResponseEnvelope::error([
                ['code' => 'payment_error', 'field' => null, 'message' => $e->getMessage()],
            ], 422);
        } catch (\Throwable $e) {
            $cid = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(8));
            error_log(sprintf('[vie][cid:%s] PaymentLogController::store: %s', $cid, $e->getMessage()));
            return ResponseEnvelope::error([
                [
                    'code'    => 'payment_error',
                    'field'   => null,
                    'message' => 'Không thể ghi nhận giao dịch thanh toán, vui lòng thử lại.',
                    'meta'    => ['correlation_id' => $cid],
                ],
            ], 500);
        }
    }
}
