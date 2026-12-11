<?php

namespace App\Jobs;

use App\Models\WhatsappConversation;
use App\Services\WhatsappAgent\WhatsappPagoMovilService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Vuelve a consultar al BDV un pago móvil que todavía no aparecía (el banco a veces tarda unos minutos).
 * Si se concilia, avisa al cliente y pasa el pedido al analista; si se agotan los reintentos, lo pasa a una persona.
 */
class RetryWhatsappPagoMovilConciliationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public int $conversationId,
        public int $attempt,
    ) {
        $this->afterCommit();
    }

    public function handle(WhatsappPagoMovilService $service): void
    {
        $conversation = WhatsappConversation::query()->find($this->conversationId);

        if ($conversation instanceof WhatsappConversation) {
            $service->retry($conversation, $this->attempt);
        }
    }
}
