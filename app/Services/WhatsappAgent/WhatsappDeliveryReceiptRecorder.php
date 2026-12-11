<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappMessageAuthor;
use App\Models\WhatsappMessage;
use App\Support\WhatsappAgent\EvolutionInboundMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Marca los mensajes salientes como entregados (doble check gris) o leídos (doble check azul).
 *
 * Nunca retrocede: un mensaje leído no vuelve a «entregado». Si el aviso llega antes de que el envío
 * guarde el id del proveedor (pasa con respuestas muy rápidas), se guarda unos minutos y se aplica
 * al terminar el envío.
 */
final class WhatsappDeliveryReceiptRecorder
{
    private const PENDING_TTL_MINUTES = 15;

    private const LEGACY_LOOKBACK_DAYS = 7;

    /**
     * @param  list<array{id: string, status: string, at: string|null}>  $receipts
     * @return int Mensajes actualizados.
     */
    public function apply(array $receipts): int
    {
        $updated = 0;

        foreach ($receipts as $receipt) {
            $at = $this->timestamp($receipt['at']);
            $message = $this->findOutbound($receipt['id']);

            if (! $message instanceof WhatsappMessage) {
                $this->rememberPending($receipt['id'], $receipt['status'], $at);

                continue;
            }

            $updated += $this->mark($message, $receipt['status'], $at) ? 1 : 0;
        }

        return $updated;
    }

    /**
     * Aplica el aviso que llegó antes de que el envío guardara el id del proveedor.
     */
    public function applyPending(WhatsappMessage $message): void
    {
        $id = (string) $message->provider_message_id;

        if ($id === '') {
            return;
        }

        $pending = Cache::pull($this->cacheKey($id));

        if (is_array($pending) && isset($pending['status'])) {
            $this->mark($message, (string) $pending['status'], $this->timestamp($pending['at'] ?? null));
        }
    }

    private function mark(WhatsappMessage $message, string $status, Carbon $at): bool
    {
        if ($status === EvolutionInboundMessage::RECEIPT_READ) {
            return WhatsappMessage::query()
                ->whereKey($message->getKey())
                ->whereNull('read_at')
                ->update([
                    'read_at' => $at,
                    'delivered_at' => DB::raw('COALESCE(delivered_at, '.DB::getPdo()->quote($at->toDateTimeString()).')'),
                ]) > 0;
        }

        return WhatsappMessage::query()
            ->whereKey($message->getKey())
            ->whereNull('delivered_at')
            ->update(['delivered_at' => $at]) > 0;
    }

    /**
     * Por la columna indexada; los mensajes enviados antes de guardarla ahí tienen el id solo en meta.
     */
    private function findOutbound(string $providerId): ?WhatsappMessage
    {
        $outbound = [WhatsappMessageAuthor::Agent->value, WhatsappMessageAuthor::Analyst->value];

        return WhatsappMessage::query()
            ->where('provider_message_id', $providerId)
            ->whereIn('author', $outbound)
            ->first(['id'])
            ?? WhatsappMessage::query()
                ->whereNull('provider_message_id')
                ->whereIn('author', $outbound)
                ->where('created_at', '>=', now()->subDays(self::LEGACY_LOOKBACK_DAYS))
                ->where('meta->provider_id', $providerId)
                ->first(['id']);
    }

    private function rememberPending(string $providerId, string $status, Carbon $at): void
    {
        $key = $this->cacheKey($providerId);
        $current = Cache::get($key);

        if (is_array($current) && ($current['status'] ?? null) === EvolutionInboundMessage::RECEIPT_READ) {
            return;
        }

        Cache::put($key, ['status' => $status, 'at' => $at->toIso8601String()], now()->addMinutes(self::PENDING_TTL_MINUTES));
    }

    private function cacheKey(string $providerId): string
    {
        return 'whatsapp-receipt:'.sha1($providerId);
    }

    private function timestamp(?string $value): Carbon
    {
        if (filled($value)) {
            try {
                $parsed = Carbon::parse((string) $value);

                if ($parsed->lessThanOrEqualTo(now()->addMinutes(5))) {
                    return $parsed->setTimezone((string) config('app.timezone'));
                }
            } catch (Throwable) {
            }
        }

        return now();
    }
}
