<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappConversationEventType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Escribe la bitácora de la bandeja WhatsApp. Una falla al registrar nunca corta la atención al
 * cliente: queda en el log de Laravel. Con llave de deduplicación el mismo hecho se registra una vez.
 */
final class WhatsappConversationEventLogger
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function record(
        int $conversationId,
        WhatsappConversationEventType $event,
        ?User $user = null,
        string $source = 'bandeja',
        ?int $targetUserId = null,
        ?string $reason = null,
        array $meta = [],
        ?string $dedupeKey = null,
    ): bool {
        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 500) : null;

        try {
            return DB::table('whatsapp_conversation_events')->insertOrIgnore([
                'whatsapp_conversation_id' => $conversationId,
                'user_id' => $user?->getKey(),
                'target_user_id' => $targetUserId,
                'event' => $event->value,
                'source' => mb_substr($source, 0, 20),
                'reason' => $reason,
                'meta' => $meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                'dedupe_key' => $dedupeKey !== null ? mb_substr($dedupeKey, 0, 120) : null,
                'created_at' => now()->format('Y-m-d H:i:s.v'),
            ]) > 0;
        } catch (Throwable $exception) {
            Log::error('Bandeja WhatsApp: no se pudo registrar en la bitácora', [
                'conversation_id' => $conversationId,
                'event' => $event->value,
                'user_id' => $user?->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
