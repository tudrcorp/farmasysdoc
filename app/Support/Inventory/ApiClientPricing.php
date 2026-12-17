<?php

declare(strict_types=1);

namespace App\Support\Inventory;

use App\Models\ApiClient;
use App\Support\Finance\DefaultVatRate;

/**
 * Precio que ve un cliente del API en el Inventario TDG: el costo unitario sin IVA más el % de ganancia
 * configurado en el cliente y, si el producto lleva IVA, el IVA vigente sobre ese precio. No usa el
 * precio de caja de la sucursal.
 *
 * - Sin % configurado en el cliente: no hay precio (`missing_margin`).
 * - Producto sin costo: no hay precio (`missing_cost`); nunca se inventa uno.
 */
final class ApiClientPricing
{
    public const SOURCE_CLIENT_MARGIN = 'client_margin';

    public const SOURCE_MISSING_MARGIN = 'missing_margin';

    public const SOURCE_MISSING_COST = 'missing_cost';

    public const MAX_PERCENTAGE = 1000;

    public static function percentage(?ApiClient $client): ?float
    {
        $value = $client?->getAttribute('profit_percentage');

        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $percentage = round((float) $value, 2);

        return $percentage >= 0 && $percentage <= self::MAX_PERCENTAGE ? $percentage : null;
    }

    /**
     * @return array{sale_price: float|null, sale_price_with_vat: float|null, price_source: string, profit_percentage: float|null}
     */
    public static function price(?float $cost, bool $appliesVat, ?float $percentage, ?float $vatPercent = null): array
    {
        if ($percentage === null) {
            return ['sale_price' => null, 'sale_price_with_vat' => null, 'price_source' => self::SOURCE_MISSING_MARGIN, 'profit_percentage' => null];
        }

        if ($cost === null || $cost <= 0.00001) {
            return ['sale_price' => null, 'sale_price_with_vat' => null, 'price_source' => self::SOURCE_MISSING_COST, 'profit_percentage' => $percentage];
        }

        $net = round($cost * (1 + $percentage / 100), 2);
        $vat = $appliesVat ? max(0.0, $vatPercent ?? DefaultVatRate::percent()) : 0.0;

        return [
            'sale_price' => $net,
            'sale_price_with_vat' => round($net * (1 + $vat / 100), 2),
            'price_source' => self::SOURCE_CLIENT_MARGIN,
            'profit_percentage' => $percentage,
        ];
    }
}
