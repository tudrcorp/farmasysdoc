<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\RelationManagers;

use App\Enums\WhatsappRecordDocumentType;
use App\Filament\Resources\WhatsappCustomerRecords\Schemas\WhatsappRecordForms;
use App\Models\User;
use App\Models\WhatsappCustomerRecord;
use App\Models\WhatsappRecordDocument;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Documentos del expediente: abrir (enlace firmado), subir, corregir tipo/paciente/fechas y archivar.
 */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    protected static ?string $title = 'Documentos';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedDocumentText;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['patient:id,full_name', 'uploadedBy:id,name']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->emptyStateHeading('Sin documentos')
            ->emptyStateDescription('Guarde aquí la cédula, los récipes e informes del cliente: desde el chat con «Guardar en expediente» o con «Subir documento».')
            ->columns([
                TextColumn::make('type')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (WhatsappRecordDocumentType $state): string => $state->shortLabel())
                    ->icon(fn (WhatsappRecordDocumentType $state): string => $state->icon())
                    ->color('gray'),
                TextColumn::make('title')
                    ->label('Documento')
                    ->state(fn (WhatsappRecordDocument $record): string => $record->displayTitle())
                    ->description(fn (WhatsappRecordDocument $record): ?string => $record->doctor_name ? 'Dr(a). '.$record->doctor_name : null)
                    ->wrap(),
                TextColumn::make('patient.full_name')
                    ->label('Paciente')
                    ->placeholder('Titular'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (WhatsappRecordDocument $record): string => $record->statusLabel())
                    ->color(fn (string $state): string => match ($state) {
                        'Vigente' => 'success',
                        'Vencido' => 'danger',
                        default => 'gray',
                    })
                    ->description(fn (WhatsappRecordDocument $record): ?string => $record->valid_until ? 'Hasta '.$record->valid_until->format('d/m/Y') : null),
                TextColumn::make('source')
                    ->label('Origen')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'sol2' => 'Enviado a Sol2',
                        'asistente' => 'Leído por el asistente',
                        'manual' => 'Subido por un analista',
                        default => 'Del chat',
                    })
                    ->description(fn (WhatsappRecordDocument $record): ?string => $record->uploadedBy?->name)
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label('Guardado')
                    ->dateTime('d/m/Y h:i A')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Tipo')
                    ->multiple()
                    ->options(WhatsappRecordDocumentType::options()),
                TernaryFilter::make('current')
                    ->label('Estado')
                    ->placeholder('Todos')
                    ->trueLabel('Solo vigentes y vencidos')
                    ->falseLabel('Solo archivados o reemplazados')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('archived_at')->whereNull('replaced_by_id'),
                        false: fn (Builder $query): Builder => $query->where(fn (Builder $inner): Builder => $inner->whereNotNull('archived_at')->orWhereNotNull('replaced_by_id')),
                        blank: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->headerActions([
                Action::make('upload')
                    ->label('Subir documento')
                    ->icon(Heroicon::ArrowUpTray)
                    ->modalHeading('Subir documento al expediente')
                    ->modalWidth(Width::Large)
                    ->schema(fn (): array => WhatsappRecordForms::documentFields($this->record(), true))
                    ->action(function (array $data, Action $action): void {
                        try {
                            app(WhatsappCustomerRecords::class)->attachStoredFile(
                                $this->record(),
                                (string) $data['file'],
                                $data['original_name'] ?? null,
                                WhatsappRecordDocumentType::from((string) $data['type']),
                                filled($data['whatsapp_record_patient_id'] ?? null) ? (int) $data['whatsapp_record_patient_id'] : null,
                                $this->actor(),
                                collect($data)->only(['title', 'issued_at', 'valid_until', 'doctor_name', 'notes'])->all(),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()->title('No se pudo subir')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();
                            $action->halt();
                        }

                        Notification::make()->title('Documento guardado')->success()->send();
                    }),
            ])
            ->recordUrl(null)
            ->recordActions([
                Action::make('open')
                    ->label('Abrir')
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->color('gray')
                    ->url(fn (WhatsappRecordDocument $record): string => $record->temporaryUrl(), shouldOpenInNewTab: true),
                Action::make('edit')
                    ->label('Corregir')
                    ->icon(Heroicon::PencilSquare)
                    ->color('gray')
                    ->visible(fn (WhatsappRecordDocument $record): bool => $record->archived_at === null)
                    ->modalHeading('Corregir documento')
                    ->modalDescription('Cambie el tipo, el paciente o las fechas. El archivo no cambia.')
                    ->modalWidth(Width::Large)
                    ->fillForm(fn (WhatsappRecordDocument $record): array => [
                        'type' => $record->type->value,
                        'whatsapp_record_patient_id' => $record->whatsapp_record_patient_id,
                        'title' => $record->title,
                        'issued_at' => $record->issued_at?->toDateString(),
                        'valid_until' => $record->valid_until?->toDateString(),
                        'doctor_name' => $record->doctor_name,
                        'notes' => $record->notes,
                    ])
                    ->schema(fn (): array => WhatsappRecordForms::documentFields($this->record(), false))
                    ->action(function (WhatsappRecordDocument $record, array $data): void {
                        app(WhatsappCustomerRecords::class)->updateDocument($record, $data, $this->actor());
                        Notification::make()->title('Documento corregido')->success()->send();
                    }),
                Action::make('archive')
                    ->label('Archivar')
                    ->icon(Heroicon::ArchiveBox)
                    ->color('danger')
                    ->visible(fn (WhatsappRecordDocument $record): bool => $record->archived_at === null)
                    ->requiresConfirmation()
                    ->modalHeading('Archivar documento')
                    ->modalDescription('Deja de contar como vigente, pero no se borra: queda en el historial con su motivo.')
                    ->schema([
                        Textarea::make('reason')
                            ->label('Motivo')
                            ->placeholder('Ej.: foto borrosa; el cliente mandó otra.')
                            ->required()
                            ->minLength(3)
                            ->maxLength(500),
                    ])
                    ->action(function (WhatsappRecordDocument $record, array $data): void {
                        app(WhatsappCustomerRecords::class)->archive($record, (string) $data['reason'], $this->actor());
                        Notification::make()->title('Documento archivado')->success()->send();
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
