<?php
declare(strict_types=1);

namespace Vie\Service\Pricing;

use Vie\DTO\PriceBreakdown;
use Vie\DTO\QuoteRequest;
use Vie\Repository\HotelRepository;
use Vie\Repository\RoomPriceRepository;
use Vie\Repository\RoomRepository;
use Vie\Repository\SurchargePriceRepository;
use Vie\Repository\SurchargeRepository;
use Vie\Repository\TicketPriceRepository;
use Vie\Support\Money;

final class PriceCalculator
{
    public function __construct(
        private readonly RoomRepository $roomRepo,
        private readonly HotelRepository $hotelRepo,
        private readonly RoomPriceRepository $roomPriceRepo,
        private readonly SurchargeRepository $surchargeRepo,
        private readonly SurchargePriceRepository $surchargePriceRepo,
        private readonly TicketPriceRepository $ticketPriceRepo,
    ) {
    }

    /**
     * @param bool $checkStock Khi true (báo giá hiển thị), thiếu quỹ phòng (stock) →
     *   coi như chưa bán online (requires_quote). Khi tạo đơn để false: tồn kho được
     *   khóa FOR UPDATE riêng trong OrderService (StockUnavailableException).
     * @param bool $enforceActive Khi true (luồng public quote/order), phòng hoặc khách sạn
     *   tạm ngưng bán (`is_active = 0`) → trả về requires_quote ("Phòng tạm ngưng bán").
     */
    public function quote(QuoteRequest $req, bool $checkStock = false, bool $enforceActive = false): PriceBreakdown
    {
        $room  = $this->roomRepo->findOrFail($req->roomId);
        $hotel = $this->hotelRepo->findOrFail((int) $room['hotel_id']);

        $nights        = $req->nightDates();
        $nightsCount   = count($nights);
        $freeAgeCap    = (int) ($room['free_children_max_age'] ?? 5);

        $guest        = new GuestComposition($req->adults, $req->childAges);
        $allocation   = new RoomAllocation($room, $guest, $req->userRooms);
        $childPolicy  = new ChildPolicy(
            $guest->childrenUnderFloor(),
            (int) $room['free_children_count'] * $allocation->numRooms(),
            $freeAgeCap,
        );
        $assessments  = self::splitPayableChildrenAcrossRooms(
            $childPolicy->assessments(),
            $allocation->numRooms(),
        );

        $isCombo = $req->bookingType === 'combo';
        $ticket  = new TicketCalculator(
            $hotel,
            $req->adults,
            $req->childAges,
            $req->checkin,
            $req->routeId,
            $this->ticketPriceRepo,
        );

        $roomActive  = (bool) ($room['is_active'] ?? true);
        $hotelActive = (bool) ($hotel['is_active'] ?? true);
        if ($enforceActive && (!$roomActive || !$hotelActive)) {
            return $this->emptyBreakdown(
                $allocation->numRooms(),
                $nightsCount,
                $guest,
                $allocation,
                $ticket,
                $isCombo,
                $assessments,
                ['Phòng tạm ngưng bán'],
                null,
            );
        }

        // Vé xe của trẻ em (combo): phần ghế tính phí ngoài số người lớn.
        // Được gom vào "phụ thu trẻ em" khi hiển thị (tổng tiền không đổi).
        $childTicketSubtotal = $isCombo
            ? max(0, $ticket->billableSeats() - $req->adults) * $ticket->ticketPrice()
            : 0;

        $messages = $allocation->messages();
        if ($childPolicy->policyFreeCount() > 0) {
            $cap1 = $freeAgeCap + 1; // Vietnamese convention: "dưới N tuổi" = age < N (so cap 5 → "dưới 6 tuổi")
            $messages[] = "Miễn phí {$childPolicy->policyFreeCount()} bé dưới {$cap1} tuổi (theo chính sách phòng)";
        }

        if ($allocation->requiresQuote()) {
            return $this->emptyBreakdown(
                $allocation->numRooms(),
                $nightsCount,
                $guest,
                $allocation,
                $ticket,
                $isCombo,
                $assessments,
                $messages,
                null,
            );
        }

        if ($isCombo && $ticket->ticketPrice() <= 0) {
            $messages[] = 'Chưa có giá vé xe cho gói combo — Liên hệ báo giá';
            return $this->emptyBreakdown(
                $allocation->numRooms(),
                $nightsCount,
                $guest,
                $allocation,
                $ticket,
                $isCombo,
                $assessments,
                $messages,
                null,
            );
        }

        $priceMap = $this->loadRoomPrices($req->roomId, $nights);

        $roomSubtotal       = 0;
        $extraAdultSubtotal = 0;
        $nightly            = [];
        $unavailableDate    = null;

        $surcharge = new SurchargeCalculator(
            $req->roomId,
            $nights,
            $assessments,
            $this->surchargeRepo,
            $this->surchargePriceRepo,
        );
        $nightlySurcharges = $surcharge->nightlyBreakdown();

        foreach ($nights as $date) {
            $row = $priceMap[$date] ?? null;
            $noPrice = $row === null || (int) ($row['is_active'] ?? 0) !== 1;
            // Quỹ phòng (stock) không đủ cho số phòng cần → chưa bán online được.
            // Chỉ áp dụng khi báo giá hiển thị; tạo đơn dùng khóa tồn kho riêng.
            $noStock = $checkStock && !$noPrice && (int) ($row['stock'] ?? 0) < $allocation->numRooms();
            if ($noPrice || $noStock) {
                $unavailableDate = $date;
                $messages[]      = $noStock
                    ? "Chưa đủ quỹ phòng cho đêm {$date}"
                    : "Hết phòng đêm {$date}";
                break;
            }

            $price = (int) $row['price'];
            // Cột extra_adult_price là NOT NULL nên luôn có giá trị (default 0). Coi 0 như
            // "không override" → fallback về room.extra_adult_price để bug "quên set PT NL
            // khi update price" không làm mất phụ thu của giường phụ.
            $rowExtraAdult   = (int) ($row['extra_adult_price'] ?? 0);
            $extraAdultPrice = $rowExtraAdult > 0
                ? $rowExtraAdult
                : (int) ($room['extra_adult_price'] ?? 0);

            $roomSubtotal       += $price * $allocation->numRooms();
            $extraAdultSubtotal += $extraAdultPrice * $allocation->extraAdultBeds();

            $nightly[] = [
                'date'              => $date,
                'price'             => $price,
                'extra_adult_price' => $extraAdultPrice,
                'ticket_price'      => $isCombo ? $ticket->ticketPrice() : 0,
                'child_surcharges'  => $nightlySurcharges[$date] ?? [],
            ];
        }

        if ($unavailableDate !== null) {
            return $this->emptyBreakdown(
                $allocation->numRooms(),
                $nightsCount,
                $guest,
                $allocation,
                $ticket,
                $isCombo,
                $assessments,
                $messages,
                $unavailableDate,
            );
        }

        if ($surcharge->requiresQuote()) {
            $messages = array_merge($messages, $surcharge->messages());
            return $this->emptyBreakdown(
                $allocation->numRooms(),
                $nightsCount,
                $guest,
                $allocation,
                $ticket,
                $isCombo,
                $assessments,
                $messages,
                null,
            );
        }

        $childSurchargeTotal = $surcharge->total();
        $ticketSubtotal      = $isCombo ? $ticket->ticketSubtotal() : 0;

        $subtotal = $roomSubtotal + $extraAdultSubtotal + $childSurchargeTotal + $ticketSubtotal;
        // Phase 3 stub: coupon discount luôn = 0. Phase 4 sẽ gọi CouponService::calc().
        $discount = 0;
        $total    = Money::roundVND(max(0, $subtotal - $discount));

        return new PriceBreakdown(
            numRooms:            $allocation->numRooms(),
            nights:              $nightsCount,
            effectiveAdults:     $guest->effectiveAdults(),
            effectiveChildren:   $guest->effectiveChildren(),
            extraAdultBeds:      $allocation->extraAdultBeds(),
            seatCount:           $isCombo ? $ticket->seatCount() : 0,
            billableSeats:       $isCombo ? $ticket->billableSeats() : 0,
            freeChildSeats:      $isCombo ? $ticket->freeSeats() : 0,
            nightly:             $nightly,
            childAssessments:    $assessments,
            roomSubtotal:        $roomSubtotal,
            extraAdultSubtotal:  $extraAdultSubtotal,
            childSurchargeTotal: $childSurchargeTotal,
            ticketSubtotal:      $ticketSubtotal,
            childTicketSubtotal: $childTicketSubtotal,
            subtotal:            $subtotal,
            discount:            $discount,
            total:               $total,
            costTotal:           0,
            requiresQuote:       false,
            roomsExpanded:       $allocation->roomsExpanded(),
            messages:            $messages,
            unavailableDate:     null,
        );
    }

    /**
     * Phân bổ các bé tính phụ thu theo round-robin qua `numRooms` để `child_index`
     * đếm lại từ 1 trong phạm vi từng phòng (khớp cấu hình `child_index_min/max` theo phòng).
     *
     * @param \Vie\DTO\ChildAssessment[] $assessments
     * @return \Vie\DTO\ChildAssessment[]
     */
    private static function splitPayableChildrenAcrossRooms(array $assessments, int $numRooms): array
    {
        $rooms = max(1, $numRooms);
        if ($rooms <= 1) {
            return $assessments;
        }

        $result       = [];
        $payableOrder = 0;
        foreach ($assessments as $item) {
            if ($item->isFree || $item->treatedAsAdult) {
                $result[] = $item;
                continue;
            }
            $perRoomIndex = intdiv($payableOrder, $rooms) + 1;
            $payableOrder++;
            $result[] = new \Vie\DTO\ChildAssessment(
                age:            $item->age,
                isFree:         $item->isFree,
                treatedAsAdult: $item->treatedAsAdult,
                childIndex:     $perRoomIndex,
            );
        }

        return $result;
    }

    private function loadRoomPrices(int $roomId, array $nights): array
    {
        if ($nights === []) {
            return [];
        }
        $rows = $this->roomPriceRepo->findByDateRange($roomId, $nights);
        $map  = [];
        foreach ($rows as $row) {
            $map[$row['date']] = $row;
        }
        return $map;
    }

    private function emptyBreakdown(
        int $numRooms,
        int $nightsCount,
        GuestComposition $guest,
        RoomAllocation $allocation,
        TicketCalculator $ticket,
        bool $isCombo,
        array $assessments,
        array $messages,
        ?string $unavailableDate,
    ): PriceBreakdown {
        return new PriceBreakdown(
            numRooms:            $numRooms,
            nights:              $nightsCount,
            effectiveAdults:     $guest->effectiveAdults(),
            effectiveChildren:   $guest->effectiveChildren(),
            extraAdultBeds:      $allocation->extraAdultBeds(),
            seatCount:           $isCombo ? $ticket->seatCount() : 0,
            billableSeats:       $isCombo ? $ticket->billableSeats() : 0,
            freeChildSeats:      $isCombo ? $ticket->freeSeats() : 0,
            nightly:             [],
            childAssessments:    $assessments,
            roomSubtotal:        0,
            extraAdultSubtotal:  0,
            childSurchargeTotal: 0,
            ticketSubtotal:      0,
            childTicketSubtotal: 0,
            subtotal:            0,
            discount:            0,
            total:               0,
            costTotal:           0,
            requiresQuote:       true,
            roomsExpanded:       $allocation->roomsExpanded(),
            messages:            $messages,
            unavailableDate:     $unavailableDate,
        );
    }
}
