<?php

namespace App\Support\Inventory;

use App\Models\Inventory;

/**
 * Estado de existencia de una fila de inventario («Bajo stock» / «Estable»). Misma regla en la tabla
 * de inventario del panel y en el API externo.
 */
final class InventoryStockHealth
{
    public const LOW = 'low';

    public const STABLE = 'stable';

    public static function key(Inventory $record): string
    {
        $threshold = (float) ($record->reorder_point ?? $record->minimum_stock ?? 0);

        return $threshold > 0 && (float) $record->quantity <= $threshold ? self::LOW : self::STABLE;
    }

    public static function label(Inventory $record): string
    {
        return self::key($record) === self::LOW ? 'Bajo stock' : 'Estable';
    }

    public static function color(Inventory $record): string
    {
        return self::key($record) === self::LOW ? 'danger' : 'success';
    }
}
