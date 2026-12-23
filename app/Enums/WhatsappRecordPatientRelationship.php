<?php

namespace App\Enums;

use App\Enums\Concerns\HasSpanishLabels;

/**
 * Relación del paciente con la persona que escribe por WhatsApp (quien compra para su mamá, su hijo…).
 */
enum WhatsappRecordPatientRelationship: string
{
    use HasSpanishLabels;

    case Holder = 'titular';
    case Mother = 'madre';
    case Father = 'padre';
    case Child = 'hijo';
    case Spouse = 'conyuge';
    case Sibling = 'hermano';
    case Grandparent = 'abuelo';
    case Other = 'otro';

    public function label(): string
    {
        return match ($this) {
            self::Holder => 'El mismo cliente',
            self::Mother => 'Madre',
            self::Father => 'Padre',
            self::Child => 'Hijo o hija',
            self::Spouse => 'Cónyuge o pareja',
            self::Sibling => 'Hermano o hermana',
            self::Grandparent => 'Abuelo o abuela',
            self::Other => 'Otro familiar o conocido',
        };
    }
}
