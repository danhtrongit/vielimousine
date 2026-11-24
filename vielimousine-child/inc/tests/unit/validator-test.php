<?php
declare(strict_types=1);

/**
 * Unit tests for Vie\Support\Validator nullable clearing (AUTH-1) and owned validation schemas.
 */

if (!function_exists('is_email')) {
    function is_email(string $email): string|false
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL);
    }
}

require __DIR__ . '/../../bootstrap.php';

use Vie\Support\Validator;
use Vie\Validation\Schemas\ActivityLogValidation;
use Vie\Validation\Schemas\HotelValidation;
use Vie\Validation\Schemas\LoginValidation;
use Vie\Validation\Schemas\MediaValidation;
use Vie\Validation\Schemas\OrderValidation;
use Vie\Validation\Schemas\RoomPriceBulkValidation;
use Vie\Validation\Schemas\RoomPriceValidation;
use Vie\Validation\Schemas\RoomValidation;
use Vie\Validation\Schemas\SurchargePriceBulkValidation;
use Vie\Validation\Schemas\SurchargePriceValidation;
use Vie\Validation\Schemas\SurchargeValidation;
use Vie\Validation\Schemas\TicketPriceBulkValidation;
use Vie\Validation\Schemas\TicketPriceValidation;
use Vie\Validation\Schemas\UserValidation;

final class ValidatorTestWpdbStub
{
    public string $prefix = 'wp_';

    public function prepare(string $sql, mixed ...$args): array
    {
        return ['sql' => $sql, 'args' => $args];
    }

    public function get_var(mixed $prepared): mixed
    {
        $sql = is_array($prepared) ? $prepared['sql'] : (string) $prepared;
        // Simulate exists: queries finding id=1, and unique: queries finding no duplicate
        if (str_contains($sql, 'AND id !=')) {
            return null;
        }
        if (str_contains($sql, 'slug =') || str_contains($sql, 'post_id =')) {
            return null;
        }
        return 1;
    }
}

$GLOBALS['wpdb'] = new ValidatorTestWpdbStub();

$pass = 0;
$fail = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail): void {
    if ($cond) {
        echo "  ✓ {$name}\n";
        $pass++;
        return;
    }
    echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    $fail++;
};

// 1. Present empty string on nullable field normalises to null so optional DB columns can be cleared.
$vClearEmpty = Validator::validate(
    ['customer_note' => ''],
    OrderValidation::updateRules(10)
);
$assert('nullable empty string passes validation', !$vClearEmpty->fails());
$assert(
    'nullable empty string sets null in validated()',
    array_key_exists('customer_note', $vClearEmpty->validated())
    && $vClearEmpty->validated()['customer_note'] === null
);

// 2. Present null on nullable field is preserved in validated().
$vClearNull = Validator::validate(
    ['customer_note' => null, 'customer_email' => ''],
    OrderValidation::updateRules(10)
);
$assert('nullable null + empty email pass validation', !$vClearNull->fails());
$assert(
    'both explicit null and empty string become null in validated()',
    $vClearNull->validated() === ['customer_email' => null, 'customer_note' => null]
);

// 3. Absent keys remain untouched (omitted from validated()).
$vAbsent = Validator::validate(
    ['voucher_code' => 'VCH-01'],
    OrderValidation::updateRules(10)
);
$assert('absent nullable keys are not injected into validated()', $vAbsent->validated() === ['voucher_code' => 'VCH-01']);

// 4. MediaValidation clearing caption/alt via empty string.
$vMedia = Validator::validate(
    ['alt' => '', 'caption' => null],
    MediaValidation::updateRules()
);
$assert('MediaValidation empty/null fields clear to null', !$vMedia->fails() && $vMedia->validated() === ['alt' => null, 'caption' => null]);

// 5. Nested nullable fields: present vs absent vs null parent.
$nestedRules = [
    'pickup'         => 'nullable|array',
    'pickup.address' => 'nullable|string',
    'pickup.note'    => 'nullable|string',
];

$vNestedClearLeaf = Validator::validate(
    ['pickup' => ['address' => '123 Lê Lợi', 'note' => '']],
    $nestedRules
);
$assert(
    'nested leaf empty string becomes null while sibling stays intact',
    !$vNestedClearLeaf->fails()
    && $vNestedClearLeaf->validated()['pickup'] === ['address' => '123 Lê Lợi', 'note' => null]
);

$vNestedNullParent = Validator::validate(
    ['pickup' => null],
    $nestedRules
);
$assert(
    'null parent array stays null instead of materialising child keys',
    !$vNestedNullParent->fails()
    && array_key_exists('pickup', $vNestedNullParent->validated())
    && $vNestedNullParent->validated()['pickup'] === null
);

$vNestedAbsent = Validator::validate([], $nestedRules);
$assert('completely absent nested group stays empty in validated()', $vNestedAbsent->validated() === []);

// 6. Wildcard nullable child rules: omitted vs explicit null.
$wildcardRules = [
    'items'              => 'required|array|min_items:1',
    'items.*.room_id'    => 'required|int',
    'items.*.child_ages' => 'nullable|array',
];
$vWildcard = Validator::validate([
    'items' => [
        ['room_id' => 1],
        ['room_id' => 2, 'child_ages' => null],
    ],
], $wildcardRules);
$assert('wildcard rules pass', !$vWildcard->fails());
$assert(
    'omitted wildcard leaf stays absent; explicit null wildcard leaf is null',
    !array_key_exists('child_ages', $vWildcard->validated()['items'][0])
    && array_key_exists('child_ages', $vWildcard->validated()['items'][1])
    && $vWildcard->validated()['items'][1]['child_ages'] === null
);

// 7. Non-nullable optional rules (UserValidation::updateRules, LoginValidation::rules, NOT NULL int rules):
//    - omitted or null -> omitted from validated() (no SQL NULL written to NOT NULL columns)
//    - empty string -> 422 validation error
$vNonNullInt = Validator::validate(['sort_order' => null], ['sort_order' => 'int|min:0']);
$assert(
    'non-nullable optional rule with null does not fail and omits key',
    !$vNonNullInt->fails() && $vNonNullInt->validated() === []
);

$vUserPartial = Validator::validate(
    ['display_name' => 'Sale Mới'],
    UserValidation::updateRules()
);
$assert(
    'UserValidation partial update succeeds and keeps only provided field',
    !$vUserPartial->fails() && $vUserPartial->validated() === ['display_name' => 'Sale Mới']
);

$vUserNullPass = Validator::validate(
    ['display_name' => 'Sale Mới', 'password' => null],
    UserValidation::updateRules()
);
$assert(
    'UserValidation null password omits password without error',
    !$vUserNullPass->fails() && $vUserNullPass->validated() === ['display_name' => 'Sale Mới']
);

$vUserEmptyEmail = Validator::validate(
    ['email' => '', 'role' => '', 'password' => ''],
    UserValidation::updateRules()
);
$assert(
    'UserValidation empty strings on NOT NULL fields fail with 422 errors',
    $vUserEmptyEmail->fails() && count($vUserEmptyEmail->errors()) === 3
);

$vLoginOmitRemember = Validator::validate(
    ['username' => 'admin', 'password' => 'secret'],
    LoginValidation::rules()
);
$assert(
    'LoginValidation omits remember when not sent',
    !$vLoginOmitRemember->fails() && !array_key_exists('remember', $vLoginOmitRemember->validated())
);

$vActivityLog = Validator::validate([
    'actor_user_id' => 1,
    'entity_type'   => 'order',
    'entity_id'     => 5,
    'action'        => 'update',
    'ip'            => '',
    'before_json'   => null,
], ActivityLogValidation::createRules());
$assert(
    'ActivityLogValidation keeps nullable DB columns as null',
    !$vActivityLog->fails()
    && $vActivityLog->validated()['ip'] === null
    && $vActivityLog->validated()['before_json'] === null
);

// 8. AUTH-1 follow-up: Hotel, Room, RoomPrice, RoomPriceBulk, Surcharge, SurchargePrice,
//    SurchargePriceBulk, TicketPrice, TicketPriceBulk validation schemas vs DDL NOT NULL columns.

// 8a. HotelValidation: NOT NULL fields omit null & reject '', DEFAULT NULL fields clear to null.
$vHotelUpdateNulls = Validator::validate([
    'sort_order'                  => null,
    'is_active'                   => null,
    'default_ticket_price'        => null,
    'ticket_free_children_count'  => null,
    'ticket_free_children_max_age'=> null,
    'address'                     => '',
    'thumbnail_id'                => null,
], HotelValidation::updateRules(5));
$assert(
    'HotelValidation::updateRules omits null NOT NULL fields and clears nullable columns to null',
    !$vHotelUpdateNulls->fails()
    && $vHotelUpdateNulls->validated() === ['address' => null, 'thumbnail_id' => null]
);

$vHotelUpdateEmpty = Validator::validate([
    'post_id'          => '',
    'name'             => '',
    'slug'             => '',
    'default_checkin'  => '',
    'default_checkout' => '',
    'is_active'        => '',
    'sort_order'       => '',
], HotelValidation::updateRules(5));
$assert(
    'HotelValidation::updateRules rejects empty string on all NOT NULL columns',
    $vHotelUpdateEmpty->fails() && count($vHotelUpdateEmpty->errors()) === 7
);

$vHotelCreate = Validator::validate([
    'name'            => 'Khách Sạn Biển',
    'post_id'         => null, // auto-created by HotelController::store
    'slug'            => '',   // auto-generated by HotelRepository::create
    'sort_order'      => null, // omitted -> DB default 0
    'default_checkin' => '',   // NOT NULL -> rejected
], HotelValidation::createRules());
$assert(
    'HotelValidation::createRules rejects empty default_checkin while allowing auto-filled post_id/slug',
    $vHotelCreate->fails()
    && count($vHotelCreate->errors()) === 1
    && $vHotelCreate->errors()[0]['field'] === 'default_checkin'
);

// 8b. RoomValidation: NOT NULL fields reject '' and omit null; DEFAULT NULL fields clear to null.
$vRoomUpdateEmpty = Validator::validate([
    'hotel_id'              => '',
    'name'                  => '',
    'included_adults'       => '',
    'max_adults'            => '',
    'max_children'          => '',
    'base_price'            => '',
    'extra_adult_price'     => '',
    'free_children_count'   => '',
    'free_children_max_age' => '',
    'is_active'             => '',
    'sort_order'            => '',
], RoomValidation::updateRules(12));
$assert(
    'RoomValidation::updateRules rejects empty string on all 11 NOT NULL columns',
    $vRoomUpdateEmpty->fails() && count($vRoomUpdateEmpty->errors()) === 11
);

$vRoomUpdateClear = Validator::validate([
    'base_price'  => null,
    'description' => '',
    'bed_type'    => null,
], RoomValidation::updateRules(12));
$assert(
    'RoomValidation::updateRules omits null base_price and clears description/bed_type to null',
    !$vRoomUpdateClear->fails()
    && $vRoomUpdateClear->validated() === ['description' => null, 'bed_type' => null]
);

// 8c. RoomPriceValidation & RoomPriceBulkValidation (CRITICAL: values.price=null must NEVER become 0).
$vRpUpdateEmpty = Validator::validate([
    'room_id'           => '',
    'date'              => '',
    'price'             => '',
    'extra_adult_price' => '',
    'stock'             => '',
    'is_active'         => '',
    'source'            => '',
], RoomPriceValidation::updateRules(1));
$assert(
    'RoomPriceValidation::updateRules rejects empty string on all 7 NOT NULL columns',
    $vRpUpdateEmpty->fails() && count($vRpUpdateEmpty->errors()) === 7
);

$bulkScope = ['room_ids' => [1], 'date_from' => '2026-12-01', 'date_to' => '2026-12-03', 'weekdays' => null];

$vRpBulkNullPrice = Validator::validate(
    ['scope' => $bulkScope, 'values' => ['price' => null, 'stock' => 5]],
    RoomPriceBulkValidation::rules()
);
$crossRpBulkNullPrice = RoomPriceBulkValidation::crossValidate($vRpBulkNullPrice->validated());
$assert(
    'RoomPriceBulkValidation rejects values.price=null in crossValidate so null never becomes 0',
    count($crossRpBulkNullPrice) === 1 && $crossRpBulkNullPrice[0]['field'] === 'values.price'
);

$vRpBulkOnlyNull = Validator::validate(
    ['scope' => $bulkScope, 'values' => ['price' => null]],
    RoomPriceBulkValidation::rules()
);
$crossRpBulkOnlyNull = RoomPriceBulkValidation::crossValidate($vRpBulkOnlyNull->validated());
$assert(
    'RoomPriceBulkValidation with only values.price=null reports values.price error',
    count($crossRpBulkOnlyNull) === 1 && $crossRpBulkOnlyNull[0]['field'] === 'values.price'
);

$vRpBulkEmptyPrice = Validator::validate(
    ['scope' => $bulkScope, 'values' => ['price' => '']],
    RoomPriceBulkValidation::rules()
);
$assert(
    'RoomPriceBulkValidation rejects values.price="" in Validator::validate',
    $vRpBulkEmptyPrice->fails() && $vRpBulkEmptyPrice->errors()[0]['field'] === 'values.price'
);

$vRpBulkValidStockOnly = Validator::validate(
    ['scope' => $bulkScope, 'values' => ['stock' => 5]],
    RoomPriceBulkValidation::rules()
);
$crossRpBulkValid = RoomPriceBulkValidation::crossValidate($vRpBulkValidStockOnly->validated());
$assert(
    'RoomPriceBulkValidation stock-only update passes and omits price key completely',
    !$vRpBulkValidStockOnly->fails()
    && $crossRpBulkValid === []
    && !array_key_exists('price', $vRpBulkValidStockOnly->validated()['values'])
    && $vRpBulkValidStockOnly->validated()['scope']['weekdays'] === null
);

// 8d. SurchargeValidation: child_index_max stays nullable; all other columns reject '' and omit null.
$vSurUpdate = Validator::validate([
    'child_index_min' => null,
    'child_index_max' => '',
    'is_free'         => true,
], SurchargeValidation::updateRules(3));
$assert(
    'SurchargeValidation keeps child_index_max nullable while omitting null child_index_min',
    !$vSurUpdate->fails()
    && $vSurUpdate->validated() === ['child_index_max' => null, 'is_free' => true]
);

$vSurUpdateEmpty = Validator::validate([
    'room_id'         => '',
    'guest_type'      => '',
    'label'           => '',
    'age_from'        => '',
    'age_to'          => '',
    'child_index_min' => '',
    'amount'          => '',
    'is_free'         => '',
    'sort_order'      => '',
    'is_active'       => '',
], SurchargeValidation::updateRules(3));
$assert(
    'SurchargeValidation::updateRules rejects empty string on all 10 NOT NULL columns',
    $vSurUpdateEmpty->fails() && count($vSurUpdateEmpty->errors()) === 10
);

// 8e. SurchargePriceValidation & SurchargePriceBulkValidation.
$vSpUpdateEmpty = Validator::validate([
    'surcharge_id' => '',
    'date'         => '',
    'amount'       => '',
    'is_active'    => '',
], SurchargePriceValidation::updateRules(2));
$assert(
    'SurchargePriceValidation::updateRules rejects empty string on all 4 NOT NULL columns',
    $vSpUpdateEmpty->fails() && count($vSpUpdateEmpty->errors()) === 4
);

$vSpBulkNull = Validator::validate([
    'scope'  => ['surcharge_ids' => [1], 'date_from' => '2026-12-01', 'date_to' => '2026-12-02'],
    'values' => ['amount' => null, 'is_active' => false],
], SurchargePriceBulkValidation::rules());
$crossSpBulkNull = SurchargePriceBulkValidation::crossValidate($vSpBulkNull->validated());
$assert(
    'SurchargePriceBulkValidation rejects values.amount=null so null never becomes 0',
    count($crossSpBulkNull) === 1 && $crossSpBulkNull[0]['field'] === 'values.amount'
);

// 8f. TicketPriceValidation & TicketPriceBulkValidation.
$vTpUpdateEmpty = Validator::validate([
    'hotel_id'     => '',
    'route_id'     => '',
    'date'         => '',
    'ticket_price' => '',
    'is_active'    => '',
], TicketPriceValidation::updateRules(2));
$assert(
    'TicketPriceValidation::updateRules rejects empty string on all 5 NOT NULL columns',
    $vTpUpdateEmpty->fails() && count($vTpUpdateEmpty->errors()) === 5
);

$vTpBulkNull = Validator::validate([
    'scope'  => ['hotel_ids' => [1], 'date_from' => '2026-12-01', 'date_to' => '2026-12-02'],
    'values' => ['ticket_price' => null, 'is_active' => true],
], TicketPriceBulkValidation::rules());
$crossTpBulkNull = TicketPriceBulkValidation::crossValidate($vTpBulkNull->validated());
$assert(
    'TicketPriceBulkValidation rejects values.ticket_price=null so null never becomes 0',
    count($crossTpBulkNull) === 1 && $crossTpBulkNull[0]['field'] === 'values.ticket_price'
);

echo "\n--- Validator: {$pass} passed, {$fail} failed ---\n";
exit($fail === 0 ? 0 : 1);
