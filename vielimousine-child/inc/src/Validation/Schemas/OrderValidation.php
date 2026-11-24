<?php
declare(strict_types=1);

namespace Vie\Validation\Schemas;

final class OrderValidation
{
    public const PARTNER_PAYMENT_STATUSES = [
        'not_created',
        'pending',
        'partial',
        'paid',
        'cancelled',
        'refunded',
    ];

    public static function createRules(): array
    {
        // Note: 'code' và 'idempotency_key' KHÔNG ở đây — system-generated:
        //   - 'code' sinh bởi OrderCodeGenerator (Phase 4)
        //   - 'idempotency_key' lấy từ header X-Idempotency-Key qua OrderController::store
        // Để client không thể inject/overwrite chúng qua POST body.
        return [
            'customer_id'            => 'required|int|exists:vie_customer,id',
            'customer_phone'         => 'required|phone',
            'customer_name'          => 'required|string|max:255',
            'customer_email'         => 'nullable|email',
            'customer_vat'           => 'nullable|array',
            'sales_user_id'          => 'nullable|int|min:1',
            'source'                 => 'required|string|max:50',
            'checkin'                => 'required|date',
            'checkout'               => 'required|date',
            'nights'                 => 'required|int|min:0',
            'adults'                 => 'required|int|min:1',
            'children'               => 'int|min:0',
            'child_ages'             => 'nullable|array',
            'customer_note'          => 'nullable|string',
            'internal_note'          => 'nullable|string',
            'pickup'                 => 'nullable|array',
            'dropoff'                => 'nullable|array',
            'subtotal'               => 'float|min:0',
            'discount'               => 'float|min:0',
            'tax'                    => 'float|min:0',
            'total'                  => 'float|min:0',
            'cost_total'             => 'float|min:0',
            'profit_total'           => 'float',
            'currency'               => 'string|max:3',
            'coupon_id'              => 'nullable|int',
            'coupon_code'            => 'nullable|string|max:50',
            'booking_quote_id'       => 'nullable|int|min:1',
            'payment_status'         => 'string|in:pending,partial,paid,refunded',
            'partner_payment_status' => 'string|in:' . implode(',', self::PARTNER_PAYMENT_STATUSES),
            'status'                 => 'string|in:pending,confirmed,cancelled,completed,no_show',
        ];
    }

    public static function updateRules(int $id): array
    {
        // PUT /orders/{id} chỉ cho phép sửa metadata.
        // Money / status / payment / coupon / invoice phải đi qua endpoint riêng:
        //   - status              → POST /orders/{id}/transition hoặc /cancel
        //   - paid_amount / payment_status → PaymentLedger (qua webhook hoặc /payments)
        //   - subtotal/total/discount → không sửa được (cancel + tạo lại)
        //   - coupon              → không sửa được sau khi tạo
        //   - invoice_number      → InvoiceService::getOrAssignNumber (LOCK TABLES)
        return [
            'customer_phone'          => 'phone',
            'customer_name'           => 'string|min:1|max:255',
            'customer_email'          => 'nullable|email',
            'customer_vat'            => 'nullable|array',
            'sales_user_id'           => 'nullable|int|min:1',
            'customer_note'           => 'nullable|string',
            'internal_note'           => 'nullable|string',
            'pickup'                  => 'nullable|array',
            'dropoff'                 => 'nullable|array',
            'partner_payment_status'  => 'string|in:' . implode(',', self::PARTNER_PAYMENT_STATUSES),
            'voucher_code'            => 'nullable|string|max:100',
            'cost_total'              => 'float|min:0',
            'profit_total'            => 'float',
        ];
    }

    public static function crossValidate(array $data): array
    {
        return self::validateSalesUserId($data['sales_user_id'] ?? null);
    }

    /**
     * Kiểm tra sales_user_id tồn tại trong wp_users và thuộc nhân sự hệ thống.
     */
    public static function validateSalesUserId(mixed $salesUserId, string $field = 'sales_user_id'): array
    {
        if ($salesUserId === null || $salesUserId === '') {
            return [];
        }

        $uid = (int) $salesUserId;
        if ($uid <= 0) {
            return [[
                'code'    => 'validation_error',
                'field'   => $field,
                'message' => "{$field} không tồn tại trong hệ thống",
            ]];
        }

        $user = function_exists('get_userdata') ? get_userdata($uid) : false;
        $allowedRoles = [
            'administrator',
            \Vie\Service\Auth\RoleInstaller::ROLE_SALES,
            \Vie\Service\Auth\RoleInstaller::ROLE_HOTEL_MANAGER,
        ];
        $roles = is_object($user) && isset($user->roles) && is_array($user->roles)
            ? $user->roles
            : [];

        if ($user === false || $user === null || array_intersect($roles, $allowedRoles) === []) {
            return [[
                'code'    => 'validation_error',
                'field'   => $field,
                'message' => "{$field} không tồn tại hoặc không thuộc nhân sự hệ thống",
            ]];
        }

        return [];
    }
}
