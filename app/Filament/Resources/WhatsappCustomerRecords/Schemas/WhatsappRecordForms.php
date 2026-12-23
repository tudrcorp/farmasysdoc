<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Schemas;

use App\Enums\WhatsappRecordDocumentType;
use App\Enums\WhatsappRecordPatientRelationship;
use App\Models\WhatsappCustomerRecord;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Campos del expediente que comparten la bandeja WhatsApp y la página del expediente.
 */
final class WhatsappRecordForms
{
    /**
     * @return array<int|string, string>
     */
    public static function patientOptions(?WhatsappCustomerRecord $record): array
    {
        if (! $record instanceof WhatsappCustomerRecord) {
            return [];
        }

        return $record->patients()->active()
            ->orderByRaw("CASE WHEN relationship = 'titular' THEN 0 ELSE 1 END")
            ->orderBy('full_name')
            ->get()
            ->mapWithKeys(fn ($patient): array => [$patient->getKey() => $patient->displayLabel()])
            ->all();
    }

    /**
     * @return list<mixed>
     */
    public static function documentFields(?WhatsappCustomerRecord $record, bool $withFile, ?WhatsappRecordDocumentType $suggested = null): array
    {
        $fields = [];

        if ($withFile) {
            $fields[] = FileUpload::make('file')
                ->label('Archivo')
                ->disk('local')
                ->directory(fn (): string => WhatsappCustomerRecords::DIRECTORY.'/'.now()->format('Y/m'))
                ->visibility('private')
                ->storeFileNamesIn('original_name')
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                ->maxSize(WhatsappCustomerRecords::MAX_UPLOAD_KB)
                ->helperText('Foto o PDF de hasta 12 MB. Se guarda en privado: solo lo ve el equipo de la bandeja.')
                ->required();
        }

        $fields[] = Grid::make(2)->schema([
            Select::make('type')
                ->label('Tipo de documento')
                ->options(WhatsappRecordDocumentType::options())
                ->default($suggested?->value ?? WhatsappRecordDocumentType::Recipe->value)
                ->native(false)
                ->live()
                ->required(),
            Select::make('whatsapp_record_patient_id')
                ->label('Paciente')
                ->options(fn (): array => self::patientOptions($record))
                ->placeholder('El mismo cliente (titular)')
                ->helperText('Si compra para otra persona, agréguela primero con «Paciente».')
                ->native(false),
        ]);

        $fields[] = TextInput::make('title')
            ->label('Descripción (opcional)')
            ->placeholder('Ej.: récipe de Losartán, informe del cardiólogo…')
            ->maxLength(160);

        $fields[] = Grid::make(3)->schema([
            DatePicker::make('issued_at')
                ->label('Fecha del documento')
                ->maxDate(now()->addDay()),
            DatePicker::make('valid_until')
                ->label('Vigente hasta')
                ->helperText('Si lo deja vacío: '.WhatsappCustomerRecords::RECIPE_VALID_DAYS.' días desde la fecha del récipe.')
                ->visible(fn (Get $get): bool => $get('type') === WhatsappRecordDocumentType::Recipe->value),
            TextInput::make('doctor_name')
                ->label('Médico')
                ->maxLength(160)
                ->visible(fn (Get $get): bool => in_array($get('type'), [WhatsappRecordDocumentType::Recipe->value, WhatsappRecordDocumentType::MedicalReport->value], true)),
        ]);

        $fields[] = Textarea::make('notes')
            ->label('Nota (opcional)')
            ->rows(2)
            ->maxLength(2000);

        return $fields;
    }

    /**
     * @return list<mixed>
     */
    public static function patientFields(): array
    {
        return [
            Grid::make(2)->schema([
                TextInput::make('full_name')
                    ->label('Nombre y apellido')
                    ->required()
                    ->minLength(3)
                    ->maxLength(160),
                Select::make('relationship')
                    ->label('¿Qué es del cliente?')
                    ->options(WhatsappRecordPatientRelationship::options())
                    ->default(WhatsappRecordPatientRelationship::Mother->value)
                    ->native(false)
                    ->required(),
            ]),
            Grid::make(3)->schema([
                Select::make('document_type')
                    ->label('Tipo')
                    ->options(['V' => 'V', 'E' => 'E', 'P' => 'P'])
                    ->default('V')
                    ->native(false),
                TextInput::make('document_number')
                    ->label('Cédula (opcional)')
                    ->regex('/^\d{5,10}$/')
                    ->validationMessages(['regex' => 'Solo números, entre 5 y 10 dígitos.']),
                DatePicker::make('birth_date')
                    ->label('Fecha de nacimiento')
                    ->maxDate(now()),
            ]),
            Textarea::make('allergies')
                ->label('Alergias')
                ->placeholder('Ej.: penicilina, AINEs. Déjelo vacío si no tiene o no se sabe.')
                ->rows(2)
                ->maxLength(2000),
            Textarea::make('conditions')
                ->label('Condiciones o enfermedades crónicas')
                ->placeholder('Ej.: hipertensión, diabetes tipo 2.')
                ->rows(2)
                ->maxLength(2000),
            Textarea::make('usual_treatment')
                ->label('Tratamiento habitual')
                ->placeholder('Ej.: Losartán 50 mg cada 12 h; Metformina 850 mg al almuerzo.')
                ->rows(2)
                ->maxLength(2000),
            Textarea::make('notes')
                ->label('Nota (opcional)')
                ->rows(2)
                ->maxLength(2000),
        ];
    }
}
