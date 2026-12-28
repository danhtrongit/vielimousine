<?php
declare(strict_types=1);

namespace Vie\Docs;

/** Khung phản hồi và các lỗi dùng chung, khớp ResponseEnvelope và RestErrorEnvelope. */
final class Envelope
{
    public const STATUS_TEXT = [
        400 => 'Yêu cầu sai định dạng',
        401 => 'Chưa xác thực',
        403 => 'Không đủ quyền',
        404 => 'Không tìm thấy',
        409 => 'Xung đột với trạng thái hiện tại',
        412 => 'Chưa đủ điều kiện cấu hình',
        422 => 'Dữ liệu không hợp lệ',
        429 => 'Gửi quá nhiều yêu cầu',
        500 => 'Lỗi máy chủ',
        503 => 'Tạm thời chưa phục vụ được',
    ];

    private const META = [
        'request_id' => 'req_3f1c9a52-7d0e-4b7a-9c55-2a8e6f0b1d34',
        'timestamp'  => '2027-03-01T09:30:00+07:00',
    ];

    public static function success(mixed $data, array $meta = []): array
    {
        return ['success' => true, 'data' => $data, 'meta' => self::META + $meta, 'errors' => null];
    }

    public static function error(string $code, string $message, ?string $field = null, ?array $meta = null): array
    {
        $error = ['code' => $code, 'field' => $field, 'message' => $message];
        if ($meta !== null) {
            $error['meta'] = $meta;
        }
        return ['success' => false, 'data' => null, 'meta' => self::META, 'errors' => [$error]];
    }

    public static function schema(array $data, array $meta = []): array
    {
        $metaSchema = Schema::infer(self::META + $meta, 'meta');
        if (isset($meta['filters_applied'])) {
            $metaSchema['properties']['filters_applied'] = [
                'type'                 => ['object', 'array'],
                'description'          => 'Các bộ lọc đã áp dụng. Là mảng rỗng [] khi không lọc gì.',
                'additionalProperties' => true,
            ];
        }
        return [
            'type'       => 'object',
            'required'   => ['success', 'data', 'meta', 'errors'],
            'properties' => [
                'success' => ['type' => 'boolean', 'const' => true, 'description' => 'true khi thành công.'],
                'data'    => isset($data['$ref']) ? $data : $data + ['description' => 'Dữ liệu trả về.'],
                'meta'    => $metaSchema,
                'errors'  => ['type' => 'null', 'description' => 'null khi thành công.'],
            ],
        ];
    }

    public static function errorSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'Khung phản hồi khi có lỗi.',
            'required'    => ['success', 'data', 'meta', 'errors'],
            'properties'  => [
                'success' => ['type' => 'boolean', 'const' => false, 'description' => 'false khi có lỗi.'],
                'data'    => ['type' => 'null', 'description' => 'null khi có lỗi.'],
                'meta'    => Schema::infer(self::META, 'meta'),
                'errors'  => ['type' => 'array', 'description' => 'Danh sách lỗi.', 'items' => [
                    'type'       => 'object',
                    'required'   => ['code', 'field', 'message'],
                    'properties' => [
                        'code'    => ['type' => 'string', 'description' => 'Mã lỗi ổn định, dùng để xử lý trong chương trình.'],
                        'field'   => ['type' => ['string', 'null'], 'description' => 'Trường gây lỗi, ví dụ items.0.checkin.'],
                        'message' => ['type' => 'string', 'description' => 'Mô tả lỗi bằng tiếng Việt.'],
                        'meta'    => ['type' => 'object', 'description' => 'Thông tin thêm, chỉ có ở một số lỗi.', 'additionalProperties' => true],
                    ],
                ]],
            ],
        ];
    }

    public static function unauthorized(bool $acceptsKey): array
    {
        $out = ['not_authenticated' => self::example('rest_forbidden', 'Chưa đăng nhập hoặc phiên đăng nhập không còn hợp lệ')];
        if ($acceptsKey) {
            $out['invalid_api_key'] = self::example('invalid_api_key', 'Khóa API không hợp lệ');
            $out['api_key_revoked'] = self::example('api_key_revoked', 'Khóa API đã bị thu hồi');
            $out['api_key_expired'] = self::example('api_key_expired', 'Khóa API đã hết hạn');
        }
        return $out;
    }

    public static function forbidden(bool $needsCapability, ?string $scope): array
    {
        $out = $needsCapability ? ['rest_forbidden' => self::example('rest_forbidden', 'Bạn không có quyền thực hiện thao tác này')] : [];
        if ($scope !== null) {
            $out['insufficient_scope'] = self::example('insufficient_scope', "Khóa API thiếu phạm vi {$scope}", ['required_scope' => $scope]);
        }
        return $out;
    }

    public static function rateLimited(): array
    {
        return ['rate_limited' => self::example('rate_limited', 'Bạn thao tác quá nhanh. Vui lòng thử lại sau 12 giây.')];
    }

    public static function rateHeaders(): array
    {
        return [
            'Retry-After'           => ['description' => 'Số giây cần đợi trước khi gửi lại.', 'schema' => ['type' => 'integer'], 'example' => 12],
            'X-RateLimit-Limit'     => ['description' => 'Số yêu cầu tối đa trong một cửa sổ.', 'schema' => ['type' => 'integer'], 'example' => 120],
            'X-RateLimit-Remaining' => ['description' => 'Số yêu cầu còn lại trong cửa sổ hiện tại.', 'schema' => ['type' => 'integer'], 'example' => 0],
        ];
    }

    private static function example(string $code, string $message, ?array $meta = null): array
    {
        return ['summary' => $message, 'value' => self::error($code, $message, null, $meta)];
    }
}
