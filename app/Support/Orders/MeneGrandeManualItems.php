<?php

declare(strict_types=1);

namespace App\Support\Orders;

/**
 * Productos no catalogados de un Pedido de Medicamentos de IntegraCorp: el analista los escribe a mano
 * porque no existen en Farmadoc. Nombre, principio activo y código son texto libre (al menos uno). Son
 * solo informativos: no entran al traslado ni a la huella que aprueba IntegraCorp.
 */
final class MeneGrandeManualItems
{
    public const FIELDS = ['name', 'active_ingredient', 'code'];

    public const TEXT_MAX = 255;

    public const MAX_QUANTITY = 100000;

    /**
     * Líneas limpias para guardar en `orders.manual_items`.
     *
     * @param  mixed  $items  lo validado en StoreMeneGrandeOrderRequest
     * @return list<array{name: string|null, active_ingredient: string|null, code: string|null, quantity: int}>
     */
    public static function clean(mixed $items): array
    {
        $clean = [];
        $items = is_array($items) ? $items : [];
        // validated() rearma los arreglos anidados campo por campo y puede desordenar los índices.
        ksort($items);

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $line = ['name' => null, 'active_ingredient' => null, 'code' => null, 'quantity' => (int) ($item['quantity'] ?? 0)];

            foreach (self::FIELDS as $field) {
                $line[$field] = self::text($item[$field] ?? null);
            }

            if (self::hasDescription($line) && $line['quantity'] >= 1 && $line['quantity'] <= self::MAX_QUANTITY) {
                $clean[] = $line;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function hasDescription(array $line): bool
    {
        foreach (self::FIELDS as $field) {
            if (self::text($line[$field] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Texto para mostrar: «Nombre · P.A.: principio activo · Cód.: código».
     *
     * @param  array<string, mixed>  $line
     */
    public static function label(array $line): string
    {
        $parts = array_filter([
            self::text($line['name'] ?? null),
            ($ingredient = self::text($line['active_ingredient'] ?? null)) !== null ? 'P.A.: '.$ingredient : null,
            ($code = self::text($line['code'] ?? null)) !== null ? 'Cód.: '.$code : null,
        ]);

        return $parts === [] ? 'Producto sin descripción' : implode(' · ', $parts);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, self::TEXT_MAX);
    }
}
