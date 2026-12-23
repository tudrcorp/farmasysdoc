<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\RelationManagers;

use App\Models\WhatsappCustomerRecord;
use App\Models\WhatsappRecordAddress;
use App\Services\Audit\AuditLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Direcciones de entrega guardadas: se agregan solas con cada pedido con delivery.
 */
class AddressesRelationManager extends RelationManager
{
    protected static string $relationship = 'addresses';

    protected static ?string $title = 'Direcciones';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedMapPin;

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('archived_at'))
            ->defaultSort('last_used_at', 'desc')
            ->emptyStateHeading('Sin direcciones guardadas')
            ->emptyStateDescription('Se guardan solas al crear un pedido con delivery desde la bandeja.')
            ->columns([
                TextColumn::make('label')
                    ->label('Nombre')
                    ->placeholder('—'),
                TextColumn::make('address')
                    ->label('Dirección')
                    ->state(fn (WhatsappRecordAddress $record): string => $record->summary())
                    ->wrap(),
                TextColumn::make('recipient_name')
                    ->label('Recibe')
                    ->placeholder('El cliente')
                    ->description(fn (WhatsappRecordAddress $record): ?string => $record->recipient_phone),
                TextColumn::make('uses_count')
                    ->label('Pedidos')
                    ->alignCenter(),
                TextColumn::make('last_used_at')
                    ->label('Último uso')
                    ->since(),
            ])
            ->recordActions([
                Action::make('map')
                    ->label('Mapa')
                    ->icon(Heroicon::Map)
                    ->color('gray')
                    ->visible(fn (WhatsappRecordAddress $record): bool => $record->latitude !== null)
                    ->url(fn (WhatsappRecordAddress $record): string => 'https://www.google.com/maps?q='.$record->latitude.','.$record->longitude, shouldOpenInNewTab: true),
                Action::make('editAddress')
                    ->label('Editar')
                    ->icon(Heroicon::PencilSquare)
                    ->color('gray')
                    ->fillForm(fn (WhatsappRecordAddress $record): array => $record->only(['label', 'address', 'reference', 'recipient_name', 'recipient_phone']))
                    ->schema([
                        TextInput::make('label')->label('Nombre (opcional)')->placeholder('Ej.: Casa, Oficina, Casa de la mamá')->maxLength(60),
                        TextInput::make('address')->label('Dirección')->required()->maxLength(500),
                        TextInput::make('reference')->label('Punto de referencia')->maxLength(255),
                        Grid::make(2)->schema([
                            TextInput::make('recipient_name')->label('Quién recibe')->maxLength(160),
                            TextInput::make('recipient_phone')->label('Teléfono de quien recibe')->maxLength(30),
                        ]),
                    ])
                    ->action(function (WhatsappRecordAddress $record, array $data): void {
                        $record->forceFill($data)->save();
                        Notification::make()->title('Dirección actualizada')->success()->send();
                    }),
                Action::make('archiveAddress')
                    ->label('Archivar')
                    ->icon(Heroicon::ArchiveBox)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Deja de sugerirse en la bandeja. No se borra.')
                    ->action(function (WhatsappRecordAddress $record): void {
                        $record->forceFill(['archived_at' => now()])->save();

                        /** @var WhatsappCustomerRecord $owner */
                        $owner = $this->getOwnerRecord();

                        AuditLogger::record(
                            'whatsapp_record_address_archived',
                            'Expediente WhatsApp · Dirección archivada',
                            WhatsappCustomerRecord::class,
                            $owner->getKey(),
                            $owner->full_name,
                            ['module' => 'whatsapp_agent', 'address_id' => $record->getKey(), 'by' => Auth::id()],
                        );

                        Notification::make()->title('Dirección archivada')->success()->send();
                    }),
            ]);
    }
}
