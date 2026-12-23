<?php

namespace App\Enums;

use App\Enums\Concerns\HasSpanishLabels;

/**
 * Tipo de documento del expediente del cliente de WhatsApp.
 */
enum WhatsappRecordDocumentType: string
{
    use HasSpanishLabels;

    case IdCard = 'cedula';
    case Recipe = 'recipe';
    case MedicalReport = 'informe';
    case LabResult = 'laboratorio';
    case Insurance = 'seguro';
    case Authorization = 'autorizacion';
    case Other = 'otro';

    public function label(): string
    {
        return match ($this) {
            self::IdCard => 'Cédula de identidad',
            self::Recipe => 'Récipe médico',
            self::MedicalReport => 'Informe médico',
            self::LabResult => 'Laboratorio o estudio',
            self::Insurance => 'Carnet de seguro o convenio',
            self::Authorization => 'Autorización o carta',
            self::Other => 'Otro documento',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::IdCard => 'Cédula',
            self::Recipe => 'Récipe',
            self::MedicalReport => 'Informe',
            self::LabResult => 'Laboratorio',
            self::Insurance => 'Seguro',
            self::Authorization => 'Autorización',
            self::Other => 'Otro',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::IdCard => 'heroicon-o-identification',
            self::Recipe => 'heroicon-o-clipboard-document-list',
            self::MedicalReport => 'heroicon-o-document-text',
            self::LabResult => 'heroicon-o-beaker',
            self::Insurance => 'heroicon-o-shield-check',
            self::Authorization => 'heroicon-o-envelope-open',
            self::Other => 'heroicon-o-paper-clip',
        };
    }

    /**
     * El documento caduca (el récipe tiene vigencia).
     */
    public function expires(): bool
    {
        return $this === self::Recipe;
    }
}
