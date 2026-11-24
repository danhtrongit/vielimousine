<?php
declare(strict_types=1);

namespace Vie\Validation\Schemas;

final class RoomPriceValidation
{
    public static function createRules(): array
    {
        return [
            'room_id'           => 'required|int|exists:vie_room,id',
            'date'              => 'required|date',
            'price'             => 'required|float|min:0',
            'extra_adult_price' => 'required|float|min:0',
            'stock'             => 'required|int|min:0',
            'is_active'         => 'bool',
            'source'            => 'string|min:1|max:30',
        ];
    }

    public static function updateRules(int $id): array
    {
        return [
            'room_id'           => 'int|exists:vie_room,id',
            'date'              => 'date',
            'price'             => 'float|min:0',
            'extra_adult_price' => 'float|min:0',
            'stock'             => 'int|min:0',
            'is_active'         => 'bool',
            'source'            => 'string|min:1|max:30',
        ];
    }
}
