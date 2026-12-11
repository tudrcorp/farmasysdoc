<?php

namespace App\Enums;

use App\Enums\Concerns\HasSpanishLabels;

/**
 * Por dónde entra y sale el WhatsApp del asistente. El asistente (n8n), la bandeja y los pedidos
 * no dependen de esto: solo cambia el canal.
 */
enum WhatsappAgentProvider: string
{
    use HasSpanishLabels;

    case Ultramsg = 'ultramsg';
    case Evolution = 'evolution';

    public function label(): string
    {
        return match ($this) {
            self::Ultramsg => 'Ultramsg',
            self::Evolution => 'Evolution API',
        };
    }
}
