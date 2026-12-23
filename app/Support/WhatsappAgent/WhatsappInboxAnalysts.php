<?php

namespace App\Support\WhatsappAgent;

use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Once;
use Throwable;

/**
 * Quién atiende la bandeja de WhatsApp para el aviso emergente, la derivación y «rechazado por todos».
 *
 * Solo cuentan los roles que tienen marcada EXPLÍCITAMENTE «Bandeja WhatsApp». Un rol con permisos «todo»
 * (lista vacía en la base, como VENTAS o DELIVERY) abre la bandeja, pero no convierte a todos sus cajeros
 * en analistas: si no, la modal saldría encima de la caja. Administradores y repartidores no cuentan.
 *
 * Todo con caché corta: se consulta en cada sondeo de la modal.
 */
final class WhatsappInboxAnalysts
{
    public const MENU_KEY = 'whatsapp_inbox';

    public const ACTIVE_MINUTES = 15;

    private const CACHE_SECONDS = 60;

    public static function isAnalyst(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return in_array((int) $user->getKey(), self::ids(), true);
    }

    /**
     * Usuarios que atienden la bandeja (rol con «Bandeja WhatsApp» marcado, sin ser administrador ni repartidor).
     *
     * @return list<int>
     */
    public static function ids(): array
    {
        return once(fn (): array => self::remember('whatsapp-inbox:analyst-ids', self::CACHE_SECONDS, function (): array {
            $roles = self::roleNames();

            if ($roles === []) {
                return [];
            }

            return User::query()
                ->where(function ($query) use ($roles): void {
                    foreach ($roles as $role) {
                        $query->orWhereJsonContains('roles', $role);
                    }
                })
                ->get()
                ->reject(fn (User $user): bool => $user->isAdministrator() || $user->isDeliveryUser())
                ->map(fn (User $user): int => (int) $user->getKey())
                ->values()
                ->all();
        }));
    }

    /**
     * Analistas con sesión activa en los últimos {@see ACTIVE_MINUTES} minutos.
     *
     * @return list<int>
     */
    public static function activeIds(): array
    {
        return once(fn (): array => self::remember('whatsapp-inbox:analyst-active-ids', 30, function (): array {
            $ids = self::ids();

            if ($ids === []) {
                return [];
            }

            return DB::table('sessions')
                ->whereIn('user_id', $ids)
                ->where('last_activity', '>=', now()->subMinutes(self::ACTIVE_MINUTES)->getTimestamp())
                ->distinct()
                ->pluck('user_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        }));
    }

    /**
     * Nombres de los roles activos que marcan explícitamente la bandeja.
     *
     * @return list<string>
     */
    public static function roleNames(): array
    {
        return self::remember('whatsapp-inbox:analyst-roles', self::CACHE_SECONDS, fn (): array => Rol::query()
            ->where('is_active', true)
            ->get(['name', 'allowed_menu_items'])
            ->filter(fn (Rol $rol): bool => is_array($rol->allowed_menu_items) && in_array(self::MENU_KEY, $rol->allowed_menu_items, true))
            ->map(fn (Rol $rol): string => (string) $rol->name)
            ->values()
            ->all());
    }

    public static function forget(): void
    {
        Once::flush();

        try {
            Cache::deleteMultiple(['whatsapp-inbox:analyst-ids', 'whatsapp-inbox:analyst-active-ids', 'whatsapp-inbox:analyst-roles']);
        } catch (Throwable) {
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private static function remember(string $key, int $seconds, callable $callback): mixed
    {
        try {
            return Cache::remember($key, $seconds, $callback);
        } catch (Throwable $exception) {
            Log::warning('Bandeja WhatsApp: caché no disponible para la lista de analistas', ['error' => $exception->getMessage()]);

            return $callback();
        }
    }
}
