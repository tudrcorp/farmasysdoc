<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\RelationManagers;

use App\Enums\WhatsappRecordPatientRelationship;
use App\Filament\Resources\WhatsappCustomerRecords\Schemas\WhatsappRecordForms;
use App\Models\User;
use App\Models\WhatsappCustomerRecord;
use App\Models\WhatsappRecordPatient;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Pacientes del expediente: el mismo cliente y las personas para quienes compra, con alergias,
 * condiciones y tratamiento habitual.
 */
class PatientsRelationManager extends RelationManager
{
    protected static string $relationship = 'patients';

    protected static ?string $title = 'Pacientes';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedUsers;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw("CASE WHEN relationship = 'titular' THEN 0 ELSE 1 END")->orderBy('full_name'))
            ->emptyStateHeading('Sin pacientes')
            ->emptyStateDescription('El titular aparece solo cuando el cliente da su nombre. Agregue aquí a las personas para quienes compra.')
            ->columns([
                TextColumn::make('full_name')
                    ->label('Paciente')
                    ->description(fn (WhatsappRecordPatient $record): string => $record->relationship->label().($record->age() !== null ? ' · '.$record->age().' años' : ''))
                    ->searchable(),
                TextColumn::make('allergies')
                    ->label('Alergias')
                    ->placeholder('—')
                    ->color(fn (?string $state): string => filled($state) ? 'danger' : 'gray')
                    ->wrap(),
                TextColumn::make('conditions')
                    ->label('Condiciones')
                    ->placeholder('—')
                    ->wrap(),
                TextColumn::make('usual_treatment')
                    ->label('Tratamiento habitual')
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->filters([
                TernaryFilter::make('active')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->trueLabel('Activos')
                    ->falseLabel('Archivados')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('archived_at'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('archived_at'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->headerActions([
                Action::make('addPatient')
                    ->label('Agregar paciente')
                    ->icon(Heroicon::UserPlus)
                    ->modalHeading('Agregar paciente')
                    ->modalWidth(Width::TwoExtraLarge)
                    ->schema(WhatsappRecordForms::patientFields())
                    ->action(function (array $data): void {
                        app(WhatsappCustomerRecords::class)->savePatient($this->record(), $data, $this->actor());
                        Notification::make()->title('Paciente agregado')->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('editPatient')
                    ->label('Editar')
                    ->icon(Heroicon::PencilSquare)
                    ->color('gray')
                    ->modalHeading('Editar paciente')
                    ->modalWidth(Width::TwoExtraLarge)
                    ->fillForm(fn (WhatsappRecordPatient $record): array => [
                        'full_name' => $record->full_name,
                        'relationship' => $record->relationship->value,
                        'document_type' => $record->document_type ?: 'V',
                        'document_number' => $record->document_number,
                        'birth_date' => $record->birth_date?->toDateString(),
                        'allergies' => $record->allergies,
                        'conditions' => $record->conditions,
                        'usual_treatment' => $record->usual_treatment,
                        'notes' => $record->notes,
                    ])
                    ->schema(WhatsappRecordForms::patientFields())
                    ->action(function (WhatsappRecordPatient $record, array $data): void {
                        app(WhatsappCustomerRecords::class)->savePatient($this->record(), $data, $this->actor(), $record);
                        Notification::make()->title('Paciente actualizado')->success()->send();
                    }),
                Action::make('archivePatient')
                    ->label('Archivar')
                    ->icon(Heroicon::ArchiveBox)
                    ->color('danger')
                    ->visible(fn (WhatsappRecordPatient $record): bool => $record->archived_at === null && $record->relationship !== WhatsappRecordPatientRelationship::Holder)
                    ->requiresConfirmation()
                    ->modalDescription('Deja de aparecer en la bandeja, pero no se borra. Sus documentos se conservan.')
                    ->action(function (WhatsappRecordPatient $record): void {
                        $record->forceFill(['archived_at' => now(), 'updated_by_user_id' => Auth::id()])->save();

                        AuditLogger::record(
                            'whatsapp_record_patient_archived',
                            'Expediente WhatsApp · Paciente archivado: '.$record->full_name,
                            WhatsappCustomerRecord::class,
                            $this->record()->getKey(),
                            $this->record()->full_name,
                            ['module' => 'whatsapp_agent', 'patient_id' => $record->getKey()],
                        );

                        Notification::make()->title('Paciente archivado')->success()->send();
                    }),
            ]);
    }

    private function record(): WhatsappCustomerRecord
    {
        /** @var WhatsappCustomerRecord $record */
        $record = $this->getOwnerRecord();

        return $record;
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
