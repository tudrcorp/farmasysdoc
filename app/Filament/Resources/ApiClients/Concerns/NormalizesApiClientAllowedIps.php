<?php

namespace App\Filament\Resources\ApiClients\Concerns;

use App\Enums\ApiClientAbility;
use Illuminate\Validation\ValidationException;

trait NormalizesApiClientAllowedIps
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeAllowedIpsInFormData(array $data): array
    {
        $raw = $data['allowed_ips'] ?? null;

        if (! is_array($raw)) {
            $data['allowed_ips'] = null;

            return $data;
        }

        $ips = array_values(array_filter($raw, fn (mixed $v): bool => is_string($v) && $v !== ''));

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                throw ValidationException::withMessages([
                    'data.allowed_ips' => "La dirección IP «{$ip}» no es válida.",
                ]);
            }
        }

        $data['allowed_ips'] = $ips === [] ? null : $ips;

        return $data;
    }

    /**
     * Solo permisos conocidos, sin repetir; vacío se guarda como NULL.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeAbilitiesInFormData(array $data): array
    {
        if (! array_key_exists('abilities', $data)) {
            return $data;
        }

        $raw = is_array($data['abilities']) ? $data['abilities'] : [];
        $abilities = array_values(array_unique(array_filter(
            $raw,
            fn (mixed $value): bool => is_string($value) && ApiClientAbility::tryFrom($value) !== null,
        )));

        $data['abilities'] = $abilities === [] ? null : $abilities;

        return $data;
    }
}
