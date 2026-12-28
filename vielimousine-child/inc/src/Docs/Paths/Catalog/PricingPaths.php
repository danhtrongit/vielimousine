<?php
declare(strict_types=1);

namespace Vie\Docs\Paths\Catalog;

use Vie\Container;
use Vie\Docs\Crud;
use Vie\Docs\Entities\EntityCatalog;
use Vie\Docs\Operation;
use Vie\Docs\PathGroup;
use Vie\Docs\Schema;
use Vie\Repository\RoomPriceRepository;
use Vie\Repository\SurchargePriceRepository;
use Vie\Repository\SurchargeRepository;
use Vie\Repository\TicketPriceRepository;
use Vie\Validation\Schemas\RoomPriceBulkValidation;
use Vie\Validation\Schemas\RoomPriceValidation;
use Vie\Validation\Schemas\SurchargePriceBulkValidation;
use Vie\Validation\Schemas\SurchargePriceValidation;
use Vie\Validation\Schemas\SurchargeValidation;
use Vie\Validation\Schemas\TicketPriceBulkValidation;
use Vie\Validation\Schemas\TicketPriceValidation;

final class PricingPaths implements PathGroup
{
    private const CAP       = 'vie_manage_pricing';
    private const NO_UNDO   = 'Không thể hoàn tác. Ngày bị xóa giá sẽ dùng lại giá mặc định.';
    private const DUPLICATE = 'Dữ liệu bị trùng lặp với bản ghi đã tồn tại';

    public static function tag(): array
    {
        return ['pricing', 'Bảng giá', 'Giá phòng, quỹ phòng, phụ thu và vé xe theo từng ngày. Ngày không có giá riêng sẽ dùng giá mặc định của loại phòng, phụ thu hoặc khách sạn.'];
    }

    public static function operations(): array
    {
        return [...self::matrix(), ...self::roomPrices(), ...self::surcharges(), ...self::surchargePrices(), ...self::ticketPrices()];
    }

    private static function matrix(): array
    {
        $matrix = [
            'room_prices'      => [EntityCatalog::example('RoomPrice')],
            'surcharge_prices' => [EntityCatalog::example('SurchargePrice')],
            'ticket_prices'    => [EntityCatalog::example('TicketPrice')],
            'date_from'        => '2027-03-01',
            'date_to'          => '2027-03-31',
        ];
        $schema = Schema::infer($matrix);
        foreach (['room_prices' => 'RoomPrice', 'surcharge_prices' => 'SurchargePrice', 'ticket_prices' => 'TicketPrice'] as $key => $entity) {
            $schema['properties'][$key]['items'] = Schema::ref($entity);
        }

        return [
            Operation::get('/pricing/matrix', 'getPricingMatrix', 'Bảng giá theo khoảng ngày', 'Lấy toàn bộ giá phòng, phụ thu và vé xe đã đặt riêng trong khoảng ngày, không phân trang.')
                ->cap(self::CAP)
                ->query('date_from', 'required|date', 'Từ ngày.', '2027-03-01')
                ->query('date_to', 'required|date', 'Đến ngày.', '2027-03-31')
                ->data($matrix, 200, $schema)
                ->fails(422, 'validation_error', 'date_from và date_to bắt buộc', 'date_from'),

            Operation::post('/pricing/cells', 'savePricingCells', 'Ghi nhiều ô giá', 'Tạo hoặc ghi đè tối đa 500 ô giá trong một lần. Ô lỗi được bỏ qua và liệt kê trong errors, các ô còn lại vẫn được lưu. Mỗi loại giá dùng ID riêng: room_price dùng room_id; surcharge_price dùng surcharge_id; ticket_price dùng hotel_id. fields của room_price nhận price, extra_adult_price, stock, is_active; surcharge_price nhận amount, is_active; ticket_price nhận ticket_price, is_active.')
                ->cap(self::CAP)
                ->body([
                    'changes'                => 'required|array|min_items:1|max_items:500',
                    'changes.*.kind'         => 'required|string|in:room_price,surcharge_price,ticket_price',
                    'changes.*.date'         => 'required|date',
                    'changes.*.room_id'      => 'int|min:1',
                    'changes.*.surcharge_id' => 'int|min:1',
                    'changes.*.hotel_id'     => 'int|min:1',
                    'changes.*.fields'       => 'required|object',
                ], ['changes' => [
                    ['kind' => 'room_price', 'date' => '2027-03-10', 'room_id' => 34, 'fields' => ['price' => 1350000, 'stock' => 5]],
                    ['kind' => 'surcharge_price', 'date' => '2027-03-10', 'surcharge_id' => 77, 'fields' => ['amount' => 250000]],
                ]])
                ->data(['saved' => 1, 'errors' => [['index' => 1, 'message' => 'Dữ liệu không hợp lệ']]])
                ->fails(422, 'too_many', 'tối đa 500 thay đổi / request', 'changes'),
        ];
    }

    private static function roomPrices(): array
    {
        $crud = new Crud('/room-prices', 'RoomPrice', 'RoomPrices', 'giá phòng', 'Room Price', 'RoomPrice', Container::get(RoomPriceRepository::class), self::CAP, self::CAP);
        return [
            $crud->list(),
            $crud->show(),
            $crud->create(RoomPriceValidation::createRules(), ['room_id' => 34, 'date' => '2027-03-10', 'price' => 1350000, 'extra_adult_price' => 300000, 'stock' => 5])
                ->fails(409, 'duplicate_entry', self::DUPLICATE),
            $crud->update(RoomPriceValidation::updateRules(1), ['price' => 1400000, 'stock' => 4])->fails(409, 'duplicate_entry', self::DUPLICATE),
            $crud->delete(self::NO_UNDO),
            self::bulk('/room-prices/bulk', 'bulkUpdateRoomPrices', 'Cập nhật giá phòng hàng loạt', RoomPriceBulkValidation::rules(), [
                'scope'  => ['room_ids' => [34], 'date_from' => '2027-03-01', 'date_to' => '2027-03-31', 'weekdays' => [6, 7]],
                'values' => ['price' => 1500000, 'stock' => 5],
            ], ['rows_affected' => 8, 'dates_count' => 8, 'rooms_count' => 1, 'cells_count' => 8]),
        ];
    }

    private static function surcharges(): array
    {
        $crud = new Crud('/surcharges', 'Surcharge', 'Surcharges', 'phụ thu', 'Surcharge', 'Surcharge', Container::get(SurchargeRepository::class), self::CAP, self::CAP);
        return [
            $crud->list(['guest_type' => ['adult', 'child']]),
            $crud->show(),
            $crud->create(SurchargeValidation::createRules(), [
                'room_id' => 34, 'guest_type' => 'child', 'label' => 'Trẻ 6 đến 11 tuổi', 'age_from' => 6, 'age_to' => 11, 'child_index_min' => 1, 'child_index_max' => 2, 'amount' => 200000,
            ]),
            $crud->update(SurchargeValidation::updateRules(1), ['amount' => 250000]),
            $crud->delete('Xóa luôn mức phụ thu theo ngày của quy tắc này, không thể hoàn tác.'),
        ];
    }

    private static function surchargePrices(): array
    {
        $crud = new Crud('/surcharge-prices', 'SurchargePrice', 'SurchargePrices', 'phụ thu theo ngày', 'Surcharge Price', 'SurchargePrice', Container::get(SurchargePriceRepository::class), self::CAP, self::CAP);
        return [
            $crud->list(),
            $crud->show(),
            $crud->create(SurchargePriceValidation::createRules(), ['surcharge_id' => 77, 'date' => '2027-03-10', 'amount' => 250000])->fails(409, 'duplicate_entry', self::DUPLICATE),
            $crud->update(SurchargePriceValidation::updateRules(1), ['amount' => 270000])->fails(409, 'duplicate_entry', self::DUPLICATE),
            $crud->delete(self::NO_UNDO),
            self::bulk('/surcharge-prices/bulk', 'bulkUpdateSurchargePrices', 'Cập nhật phụ thu hàng loạt', SurchargePriceBulkValidation::rules(), [
                'scope'  => ['surcharge_ids' => [77], 'date_from' => '2027-03-01', 'date_to' => '2027-03-31', 'weekdays' => [6, 7]],
                'values' => ['amount' => 250000],
            ], ['rows_affected' => 8, 'dates_count' => 8, 'surcharges_count' => 1, 'cells_count' => 8]),
        ];
    }

    private static function ticketPrices(): array
    {
        $crud = new Crud('/ticket-prices', 'TicketPrice', 'TicketPrices', 'giá vé xe', 'Ticket Price', 'TicketPrice', Container::get(TicketPriceRepository::class), self::CAP, self::CAP);
        return [
            $crud->list(),
            $crud->show(),
            $crud->create(TicketPriceValidation::createRules(), ['hotel_id' => 12, 'date' => '2027-03-10', 'ticket_price' => 380000])->fails(409, 'duplicate_entry', self::DUPLICATE),
            $crud->update(TicketPriceValidation::updateRules(1), ['ticket_price' => 390000])->fails(409, 'duplicate_entry', self::DUPLICATE),
            $crud->delete(self::NO_UNDO),
            self::bulk('/ticket-prices/bulk', 'bulkUpdateTicketPrices', 'Cập nhật giá vé xe hàng loạt', TicketPriceBulkValidation::rules(), [
                'scope'  => ['hotel_ids' => [12], 'date_from' => '2027-03-01', 'date_to' => '2027-03-31'],
                'values' => ['ticket_price' => 380000],
            ], ['rows_affected' => 31, 'dates_count' => 31, 'hotels_count' => 1, 'cells_count' => 31]),
        ];
    }

    private static function bulk(string $path, string $id, string $summary, array $rules, array $example, array $result): Operation
    {
        return Operation::post($path, $id, $summary, 'Ghi cùng một giá trị cho nhiều đối tượng trong khoảng ngày, tối đa 365 ngày. Ngày đã có giá riêng sẽ bị ghi đè; trường không gửi được giữ nguyên.')
            ->cap(self::CAP)
            ->body($rules, $example)
            ->data($result)
            ->danger('Ghi đè giá hiện có trên diện rộng và không thể hoàn tác.')
            ->fails(422, 'validation_error', 'scope.date_to phải >= date_from', 'scope.date_to')
            ->fails(500, 'bulk_failed', 'Không thể cập nhật giá phòng hàng loạt, vui lòng thử lại.');
    }
}
