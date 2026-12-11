<?php

namespace App\Support\WhatsappAgent;

use App\Enums\VenezuelanPagoMovilBank;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Lleva lo que lee MariamIA en la captura (o lo que dice el cliente) al formato exacto que pide
 * la conciliación de Pagomóvil BDV: monto con punto decimal, referencia solo dígitos, fecha AAAA-MM-DD,
 * banco por su código de 4 dígitos, teléfono 04XXXXXXXXX y cédula V12345678.
 */
final class PagoMovilFormat
{
    /**
     * «Bs 155.149,34», «155149.34», «Bs.S 1.234,5» o 1234.5 → 1234.50. Null si no hay un monto claro o es en dólares.
     */
    public static function amount(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? round((float) $value, 2) : null;
        }

        $text = trim((string) $value);

        if ($text === '' || preg_match('/\$|usd|us\$|dólar|dolar/i', $text) === 1) {
            return null;
        }

        $number = (string) preg_replace('/[^\d.,]/', '', $text);

        if ($number === '') {
            return null;
        }

        $lastComma = strrpos($number, ',');
        $lastDot = strrpos($number, '.');

        if ($lastComma !== false && ($lastDot === false || $lastComma > $lastDot)) {
            $number = str_replace(['.', ','], ['', '.'], $number);
        } elseif ($lastDot !== false && $lastComma !== false) {
            $number = str_replace(',', '', $number);
        } elseif ($lastDot !== false && substr_count($number, '.') > 1) {
            $number = str_replace('.', '', $number);
        } elseif ($lastDot !== false && strlen($number) - $lastDot - 1 === 3 && $lastDot <= 3) {
            $number = str_replace('.', '', $number);
        }

        if (! is_numeric($number) || (float) $number <= 0) {
            return null;
        }

        return round((float) $number, 2);
    }

    public static function amountForBdv(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /**
     * Solo los dígitos de la referencia (6 a 20).
     */
    public static function reference(mixed $value): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $value);

        return strlen($digits) >= 6 && strlen($digits) <= 20 ? $digits : null;
    }

    /**
     * Fecha del pago en AAAA-MM-DD. Acepta «09/12/2026», «9-12-26», «2026-12-09 14:30» o «09 dic 2026».
     */
    public static function date(mixed $value): ?string
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        if (preg_match('/(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $text, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }

        if (preg_match('/(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})/', $text, $m) === 1) {
            $year = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];

            return checkdate((int) $m[2], (int) $m[1], $year) ? sprintf('%04d-%02d-%02d', $year, $m[2], $m[1]) : null;
        }

        $months = ['ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12];

        if (preg_match('/(\d{1,2})\s*(?:de\s+)?([a-záéíóú]{3})[a-záéíóú]*\.?\s*(?:de\s+)?(\d{4})/iu', $text, $m) === 1) {
            $month = $months[mb_strtolower(mb_substr($m[2], 0, 3))] ?? null;

            return $month !== null && checkdate($month, (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $month, $m[1]) : null;
        }

        try {
            return Carbon::parse($text)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Banco por código (0102) o por nombre («Banesco», «BDV», «Bco. de Venezuela», «Mercantil»…).
     */
    public static function bank(mixed $value): ?VenezuelanPagoMovilBank
    {
        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        if (preg_match('/\b(0\d{3})\b/', $text, $m) === 1 && ($bank = VenezuelanPagoMovilBank::tryFrom($m[1])) !== null) {
            return $bank;
        }

        $normalized = self::plain($text);

        $aliases = [
            'bdv' => VenezuelanPagoMovilBank::BancoDeVenezuela,
            'bco de venezuela' => VenezuelanPagoMovilBank::BancoDeVenezuela,
            'bnc' => VenezuelanPagoMovilBank::BancoNacionalDeCredito,
            'bod' => VenezuelanPagoMovilBank::BancoNacionalDeCredito,
            'provincial' => VenezuelanPagoMovilBank::BbvaProvincial,
            'bbva' => VenezuelanPagoMovilBank::BbvaProvincial,
            'mercantil' => VenezuelanPagoMovilBank::BancoMercantil,
            'venezolano de credito' => VenezuelanPagoMovilBank::BancoVenezolanoDeCredito,
            'bvc' => VenezuelanPagoMovilBank::BancoVenezolanoDeCredito,
            'fondo comun' => VenezuelanPagoMovilBank::BancoFondoComun,
            'bfc' => VenezuelanPagoMovilBank::BancoFondoComun,
            'tesoro' => VenezuelanPagoMovilBank::BancoDelTesoro,
            'bicentenario' => VenezuelanPagoMovilBank::BancoBicentenario,
            '100% banco' => VenezuelanPagoMovilBank::CienPorCientoBanco,
            'cien por ciento' => VenezuelanPagoMovilBank::CienPorCientoBanco,
            'agricola' => VenezuelanPagoMovilBank::BancoAgricolaDeVenezuela,
            'r4' => VenezuelanPagoMovilBank::MiBanco,
            'mi banco' => VenezuelanPagoMovilBank::MiBanco,
            '58' => VenezuelanPagoMovilBank::N58BancoDigital,
        ];

        foreach ($aliases as $alias => $bank) {
            if (preg_match('/(^|[^a-z0-9])'.preg_quote($alias, '/').'([^a-z0-9]|$)/', $normalized) === 1) {
                return $bank;
            }
        }

        foreach (VenezuelanPagoMovilBank::cases() as $bank) {
            $name = self::plain($bank->bankName());
            $short = trim((string) preg_replace('/^banco (de |del )?/', '', $name));

            if (str_contains($normalized, $name) || ($short !== '' && strlen($short) >= 5 && str_contains($normalized, $short))) {
                return $bank;
            }
        }

        return null;
    }

    /**
     * Teléfono venezolano en formato 04XXXXXXXXX (el que pide el BDV). Null si no es un celular válido.
     */
    public static function phone(mixed $value): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $value);

        if (str_starts_with($digits, '0058')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '58') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '4')) {
            $digits = '0'.$digits;
        }

        return preg_match('/^04(12|14|16|24|26|22)\d{7}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * 04241234567 → 0424-123.45.67 (fácil de copiar y de leer en WhatsApp).
     */
    public static function phoneForDisplay(string $phone): string
    {
        $normalized = self::phone($phone) ?? $phone;

        return strlen($normalized) === 11
            ? substr($normalized, 0, 4).'-'.substr($normalized, 4, 3).'.'.substr($normalized, 7, 2).'.'.substr($normalized, 9, 2)
            : $normalized;
    }

    /**
     * Cédula del pagador para el BDV: letra + número (V12345678).
     */
    public static function document(?string $type, mixed $number): ?string
    {
        $raw = strtoupper(trim((string) $number));
        $letter = strtoupper(trim((string) $type));

        if (preg_match('/^([VEJGP])\W*(\d+)$/', $raw, $m) === 1) {
            [$letter, $raw] = [$m[1], $m[2]];
        }

        $digits = (string) preg_replace('/\D+/', '', $raw);

        if (strlen($digits) < 5 || strlen($digits) > 10) {
            return null;
        }

        return (in_array($letter, ['V', 'E', 'J', 'G', 'P'], true) ? $letter : 'V').$digits;
    }

    /**
     * J410867655 → J-41086765-5.
     */
    public static function rifForDisplay(?string $rif): ?string
    {
        $raw = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $rif));

        if (preg_match('/^([VEJGP])(\d{8})(\d)$/', $raw, $m) === 1) {
            return $m[1].'-'.$m[2].'-'.$m[3];
        }

        return $raw !== '' ? $raw : null;
    }

    /**
     * 1234.5 → «Bs. 1.234,50».
     */
    public static function bolivares(float $amount): string
    {
        return 'Bs. '.number_format($amount, 2, ',', '.');
    }

    private static function plain(string $text): string
    {
        $text = mb_strtolower($text);
        $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9%]+/', ' ', $text)));
    }
}
