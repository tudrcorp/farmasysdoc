<?php

namespace App\Enums;

use App\Enums\Concerns\HasSpanishLabels;

/**
 * Lo que puede pasarle a un caso en la bandeja WhatsApp, para la bitácora de analistas.
 */
enum WhatsappConversationEventType: string
{
    use HasSpanishLabels;

    case Escalated = 'llego';
    case Shown = 'mostrado';
    case Taken = 'tomado';
    case Declined = 'rechazado';
    case Derived = 'derivado';
    case Dismissed = 'aviso-cerrado';
    case Assigned = 'asignado';
    case Returned = 'devuelto-asistente';
    case Closed = 'cerrado';
    case AllDeclined = 'rechazado-por-todos';

    public function label(): string
    {
        return match ($this) {
            self::Escalated => 'Llegó a la bandeja',
            self::Shown => 'Se le mostró el aviso',
            self::Taken => 'Tomó el caso',
            self::Declined => 'Rechazó el caso',
            self::Derived => 'Derivó a un compañero',
            self::Dismissed => 'Cerró el aviso sin atender',
            self::Assigned => 'Asignó desde la bandeja',
            self::Returned => 'Devolvió al asistente',
            self::Closed => 'Cerró la conversación',
            self::AllDeclined => 'Rechazado por todos los analistas',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Taken => 'success',
            self::Declined, self::AllDeclined => 'danger',
            self::Dismissed => 'warning',
            self::Derived, self::Assigned => 'info',
            self::Escalated => 'primary',
            default => 'gray',
        };
    }
}
