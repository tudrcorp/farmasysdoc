<?php

namespace App\Support\WhatsappAgent;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Contador que sube cuando cambia algo que decide quién ve el aviso de caso entrante (estado, analista,
 * cierre). El aviso de cada analista sondea solo este número y consulta la base cuando cambia, así el
 * costo no crece con la cantidad de analistas conectados.
 */
final class WhatsappInboxPulse
{
    private const KEY = 'whatsapp-inbox:pulse';

    public static function bump(): void
    {
        self::increment();

        try {
            if (DB::transactionLevel() > 0) {
                DB::afterCommit(static fn () => self::increment());
            }
        } catch (Throwable) {
        }
    }

    public static function current(): ?string
    {
        try {
            $value = Cache::get(self::KEY);

            return is_numeric($value) ? (string) $value : '0';
        } catch (Throwable) {
            return null;
        }
    }

    private static function increment(): void
    {
        try {
            Cache::add(self::KEY, 0, now()->addDays(7));
            Cache::increment(self::KEY);
        } catch (Throwable) {
        }
    }
}
