<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Sales;

use Vie\Container;
use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Repository\BookingQuoteRepository;
use Vie\Validation\Schemas\BookingQuoteValidation;

final class BookingQuotePaths implements PathGroup
{
    private const READ  = ['vie_view_own_booking_quotes', 'vie_view_all_booking_quotes'];
    private const WRITE = 'vie_create_booking_quotes';

    public static function tag(): array
    {
        return ['booking-quotes', 'Báo giá', 'Soạn, phát hành và theo dõi báo giá gửi khách. Báo giá đi theo thứ tự nháp, phát hành, rồi chuyển thành đơn nháp. Chỉ sửa được khi còn là nháp.'];
    }

    public static function operations(): array
    {
        $body = [
            'customer_name' => 'Nguyễn Văn Mẫu', 'customer_phone' => '0900000002', 'title' => 'Nghỉ dưỡng Vũng Tàu 3 ngày 2 đêm',
            'items' => [['room_id' => 34, 'booking_type' => 'room', 'checkin' => '2027-03-10', 'checkout' => '2027-03-12', 'adults' => 2, 'child_ages' => [4], 'user_rooms' => 0]],
            'deposit_type' => 'percent', 'deposit_value' => 30, 'valid_until' => '2027-03-05 18:00',
        ];
        $repo = Container::get(BookingQuoteRepository::class);

        return [
            Operation::get('/booking-quotes', 'listBookingQuotes', 'Danh sách báo giá', 'Tài khoản không có quyền xem mọi báo giá chỉ thấy báo giá của mình. status=expired lọc các báo giá đã phát hành nhưng quá hạn.')
                ->cap(...self::READ)
                ->listQuery($repo, ['status' => ['draft', 'published', 'expired', 'revoked']], false)
                ->page('BookingQuote', $repo, false),
            self::one(Operation::get('/booking-quotes/{id}', 'getBookingQuote', 'Chi tiết báo giá', 'Lấy báo giá kèm lịch sử thanh toán và các giao dịch cần đối soát.'))
                ->cap(...self::READ)
                ->entity('BookingQuoteDetail'),
            self::invalid(Operation::post('/booking-quotes', 'createBookingQuote', 'Tạo báo giá', 'Tạo báo giá nháp. Khi có items, hệ thống tự tính giá và sinh lines; nếu không, gửi lines để tự nhập nội dung. Các trường số phải là số nguyên, không nhận chuỗi.')
                ->cap(self::WRITE)
                ->body(self::rules(), $body)
                ->data(EntityCatalog::exampleWith('BookingQuote', self::draftState()), 201, Schema::ref('BookingQuote'))),
            self::invalid(self::one(Operation::update('/booking-quotes/{id}', 'updateBookingQuote', 'Sửa báo giá', 'Chỉ sửa được báo giá nháp. Chỉ các trường được gửi mới thay đổi.'))
                ->cap(self::WRITE)
                ->body(self::rules(), ['title' => 'Nghỉ dưỡng Vũng Tàu cuối tuần', 'discount' => 100000])
                ->data(EntityCatalog::exampleWith('BookingQuote', self::draftState()), 200, Schema::ref('BookingQuote')))
                ->fails(409, 'quote_immutable', 'Báo giá đã phát hành hoặc thu hồi không thể chỉnh sửa'),
            self::one(Operation::post('/booking-quotes/{id}/publish', 'publishBookingQuote', 'Phát hành báo giá', 'Khóa nội dung và mở đường dẫn công khai cho khách xem, thanh toán. Cần có tên và số điện thoại khách, tiêu đề, lựa chọn phòng, dòng giá và hạn hiệu lực trong tương lai.'))
                ->cap(self::WRITE)
                ->entity('BookingQuote')
                ->danger('Sau khi phát hành không sửa được nội dung. Muốn thay đổi phải thu hồi và nhân bản.')
                ->fails(409, 'invalid_quote_state', 'Chỉ báo giá nháp mới có thể phát hành')
                ->fails(422, 'validation_error', 'valid_until phải là thời điểm trong tương lai', 'valid_until'),
            self::one(Operation::post('/booking-quotes/{id}/revoke', 'revokeBookingQuote', 'Thu hồi báo giá', 'Đóng đường dẫn công khai. Không thu hồi được khi đã có thanh toán hoặc đang chờ đối soát.'))
                ->cap(self::WRITE)
                ->data(EntityCatalog::exampleWith('BookingQuote', ['status' => 'revoked', 'effective_status' => 'revoked', 'can_checkout' => false]), 200, Schema::ref('BookingQuote'))
                ->danger('Khách không xem và thanh toán được nữa. Không thể khôi phục.')
                ->fails(409, 'invalid_quote_state', 'Chỉ báo giá đang phát hành mới có thể thu hồi')
                ->fails(409, 'quote_has_payments', 'Không thể thu hồi báo giá đã phát sinh thanh toán hoặc đang chờ đối soát'),
            self::one(Operation::post('/booking-quotes/{id}/duplicate', 'duplicateBookingQuote', 'Nhân bản báo giá', 'Tạo báo giá nháp mới từ nội dung có sẵn.'))
                ->cap(self::WRITE)
                ->data(EntityCatalog::exampleWith('BookingQuote', ['id' => 57] + self::draftState()), 201, Schema::ref('BookingQuote')),
            self::one(Operation::post('/booking-quotes/{id}/order-draft', 'createOrderDraftFromQuote', 'Tạo đơn nháp từ báo giá', 'Chuyển báo giá đang hiệu lực thành đơn nháp. Không cần nội dung gửi lên. Mỗi báo giá chỉ tạo được một đơn hàng.'))
                ->cap('vie_create_orders')
                ->data(EntityCatalog::exampleWith('Order', ['id' => 1030, 'code' => null, 'status' => 'draft', 'booking_quote_id' => 56]), 201, Schema::ref('Order'))
                ->fails(409, 'invalid_quote_state', 'Báo giá đã hết hạn, không thể tạo đơn')
                ->fails(409, 'booking_quote_already_converted', 'Báo giá này đã được chuyển thành đơn hàng', 'booking_quote_id')
                ->fails(422, 'quote_items_required', 'Báo giá chưa có lựa chọn phòng để tạo đơn', 'items'),
            self::one(Operation::post('/booking-quotes/{id}/payment-review/resolve', 'resolveBookingQuotePayment', 'Xử lý giao dịch cần đối soát', 'Chấp nhận (accept) hoặc bỏ qua (dismiss) giao dịch có số tiền hoặc nội dung không khớp.'))
                ->cap(self::WRITE)
                ->body(['receipt_id' => 'nullable|int|min:1', 'action' => 'required|string|in:accept,dismiss'], ['receipt_id' => 71, 'action' => 'accept'])
                ->entity('BookingQuoteDetail')
                ->danger('Chấp nhận sẽ ghi nhận số tiền đã thu cho báo giá. Không thể hoàn tác.')
                ->fails(404, 'receipt_not_found', 'Không tìm thấy giao dịch cần đối soát.', 'receipt_id')
                ->fails(409, 'receipt_already_resolved', 'Giao dịch này đã được xử lý trước đó.', 'receipt_id')
                ->fails(422, 'validation_error', 'Hành động xử lý đối soát phải là accept hoặc dismiss.', 'action'),
        ];
    }

    /** Rule của controller cộng phần kiểm tra chi tiết trong BookingQuoteValidation::normalize(). */
    private static function rules(): array
    {
        return array_merge(BookingQuoteValidation::rules(), [
            'discount'             => 'int|min:0|max:999999999999',
            'deposit_type'         => 'string|in:percent,fixed',
            'deposit_value'        => 'int|min:0|max:999999999999',
            'lines.*.label'        => 'string|max:255',
            'lines.*.quantity'     => 'int|min:1|max:1000',
            'lines.*.unit'         => 'string|max:100',
            'lines.*.unit_price'   => 'int|min:0|max:999999999999',
            'items.*.room_id'      => 'required|int|min:1',
            'items.*.booking_type' => 'required|string|in:room,combo',
            'items.*.checkin'      => 'required|date',
            'items.*.checkout'     => 'required|date',
            'items.*.adults'       => 'required|int|min:1|max:20',
            'items.*.child_ages'   => 'array|max_items:10',
            'items.*.user_rooms'   => 'int|min:0|max:10',
        ]);
    }

    private static function draftState(): array
    {
        return ['status' => 'draft', 'effective_status' => 'draft', 'published_at' => null, 'can_checkout' => false];
    }

    private static function one(Operation $op): Operation
    {
        return $op->pathParam('id', 'ID báo giá.', 56)
            ->fails(403, 'forbidden', 'Bạn không có quyền thao tác báo giá này.')
            ->fails(404, 'not_found', 'Báo giá không tồn tại');
    }

    private static function invalid(Operation $op): Operation
    {
        return $op->fails(422, 'validation_error', 'Giảm giá không được vượt quá tạm tính', 'discount')
            ->fails(422, 'customer_not_found', 'Khách hàng không tồn tại', 'customer_id')
            ->fails(500, 'save_failed', 'Không thể tạo báo giá lúc này');
    }
}
