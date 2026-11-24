<?php
declare(strict_types=1);

namespace Vie\Validation\Schemas;

final class SurchargePriceValidation
{
    public static function createRules(): array
    {
        return [
            'surcharge_id' => 'required|int|exists:vie_surcharge,id',
            'date'         => 'required|date',
            'amount'       => 'required|float|min:0',
            'is_active'    => 'bool',
        ];
    }

    public static function updateRules(int $id): array
    {
        return [
            'surcharge_id' => 'int|exists:vie_surcharge,id',
            'date'         => 'date',
            'amount'       => 'float|min:0',
            'is_active'    => 'bool',
        ];
    }
}
