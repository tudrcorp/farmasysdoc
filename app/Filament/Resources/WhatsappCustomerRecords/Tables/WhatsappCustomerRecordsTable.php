<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Tables;

use App\Enums\WhatsappRecordDocumentType;
use App\Models\WhatsappCustomerRecord;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class WhatsappCustomerRecordsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('contacts:id,whatsapp_customer_record_id,phone,full_name,profile_name')
                ->withCount([
                    'patients' => fn (Builder $patients): Builder => $patients->whereNull('archived_at'),
                    'documents' => fn (Builder $documents): Builder => $documents->whereNull('archived_at')->whereNull('replaced_by_id'),
                ])
                ->withMax(['documents as recipe_valid_until' => fn (Builder $documents): Builder => $documents
                    ->where('type', WhatsappRecordDocumentType::Recipe->value)
                    ->whereNull('archived_at')], 'valid_until'))
            ->defaultSort('updated_at', 'desc')
            ->searchPlaceholder('Nombre, cédula o teléfono')
            ->emptyStateIcon(Heroicon::FolderOpen)
            ->emptyStateHeading('Todavía no hay expedientes')
            ->emptyStateDescription('Se crean solos con los casos derivados desde Sol2 / Sol3: al guardar el primer documento, paciente o pedido con delivery.')
            ->columns([
                TextColumn::make('full_name')
                    ->label('Cliente')
                    ->state(fn (WhatsappCustomerRecord $record): string => $record->displayName())
                    ->description(fn (WhatsappCustomerRecord $record): ?string => $record->formattedDocument())
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $inner) use ($search): void {
                        $digits = (string) preg_replace('/\D+/', '', $search);

                        $inner->where('full_name', 'like', '%'.$search.'%')
                            ->when($digits !== '', fn (Builder $byDigits): Builder => $byDigits
                                ->orWhere('document_number', 'like', '%'.$digits.'%')
                                ->orWhereHas('contacts', fn (Builder $contacts): Builder => $contacts->where('phone', 'like', '%'.ltrim($digits, '0').'%')));
                    })),
                TextColumn::make('phones')
                    ->label('Teléfono')
                    ->state(fn (WhatsappCustomerRecord $record): string => (string) ($record->contacts->first()?->localPhone() ?? '—')),
                TextColumn::make('patients_count')
                    ->label('Pacientes')
                    ->alignCenter(),
                TextColumn::make('documents_count')
                    ->label('Documentos')
                    ->alignCenter(),
                TextColumn::make('recipe_valid_until')
                    ->label('Récipe')
                    ->badge()
                    ->state(fn (WhatsappCustomerRecord $record): string => match (true) {
                        $record->recipe_valid_until === null => 'Sin récipe',
                        now()->startOfDay()->greaterThan(Carbon::parse($record->recipe_valid_until)) => 'Vencido',
                        default => 'Vigente hasta '.Carbon::parse($record->recipe_valid_until)->format('d/m/Y'),
                    })
                    ->color(fn (string $state): string => match (true) {
                        str_starts_with($state, 'Vigente') => 'success',
                        $state === 'Vencido' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('updated_at')
                    ->label('Actualizado')
                    ->since()
                    ->sortable(),
            ])
            ->recordActions([
                ViewAction::make()->label('Abrir'),
            ]);
    }
}
