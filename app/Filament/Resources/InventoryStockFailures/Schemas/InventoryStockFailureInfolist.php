<?php

namespace App\Filament\Resources\InventoryStockFailures\Schemas;

use App\Filament\Resources\Products\ProductResource;
use App\Models\InventoryStockFailure;
use App\Support\Inventory\InventoryQuantityFormat;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class InventoryStockFailureInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Evento')
                    ->description(fn (InventoryStockFailure $record): string => $record->isFromTelemedicine()
                        ? 'Falla de telemedicina informada por IntegraCorp.'
                        : 'Intento de venta con existencia cero detectado en la caja registradora.')
                    ->icon(Heroicon::ExclamationTriangle)
                    ->schema([
                        TextEntry::make('id')
                            ->label('ID registro')
                            ->badge()
                            ->color('gray'),
                        TextEntry::make('created_at')
                            ->label('Fecha y hora')
                            ->dateTime('d/m/Y H:i')
                            ->icon(Heroicon::Clock),
                        TextEntry::make('quantity')
                            ->label('Existencia reportada')
                            ->formatStateUsing(fn (mixed $state): string => InventoryQuantityFormat::display($state))
                            ->badge()
                            ->color('danger')
                            ->icon(Heroicon::ArchiveBoxXMark),
                    ])
                    ->columns(3),
                Section::make('Producto y sucursal')
                    ->description('Datos capturados al momento del escaneo o búsqueda.')
                    ->icon(Heroicon::Cube)
                    ->schema([
                        TextEntry::make('branch.name')
                            ->label('Sucursal')
                            ->badge()
                            ->color('info')
                            ->icon(Heroicon::BuildingStorefront),
                        TextEntry::make('product_name')
                            ->label('Producto')
                            ->icon(Heroicon::Tag)
                            ->columnSpanFull(),
                        TextEntry::make('product_code')
                            ->label('Código del producto')
                            ->badge()
                            ->color('primary')
                            ->copyable()
                            ->copyMessage('Código copiado'),
                        TextEntry::make('product.name')
                            ->label('Producto en catálogo')
                            ->placeholder('—')
                            ->url(fn (InventoryStockFailure $record): ?string => $record->product_id
                                ? ProductResource::getUrl('view', ['record' => $record->product_id], isAbsolute: false)
                                : null)
                            ->color('primary')
                            ->visible(fn (InventoryStockFailure $record): bool => $record->product_id > 0),
                    ])
                    ->columns(2),
                Section::make('Telemedicina (IntegraCorp)')
                    ->description('Datos de la falla en IntegraCorp. Se actualizan solos cuando Operaciones la revisa.')
                    ->icon(Heroicon::Heart)
                    ->visible(fn (InventoryStockFailure $record): bool => $record->isFromTelemedicine())
                    ->schema([
                        TextEntry::make('external_reference')->label('Referencia')->badge()->color('gray')->copyable(),
                        TextEntry::make('reason')->label('Motivo')->formatStateUsing(fn (?string $state): string => InventoryStockFailure::reasonLabel($state))->badge()->color('danger'),
                        TextEntry::make('stage')->label('Etapa')->formatStateUsing(fn (?string $state): string => InventoryStockFailure::stageLabel($state)),
                        TextEntry::make('requested_quantity')->label('Cantidad indicada')->formatStateUsing(fn (mixed $state): string => InventoryQuantityFormat::display($state))->placeholder('—'),
                        TextEntry::make('is_covered')->label('Cobertura')->formatStateUsing(fn (?bool $state): string => $state === null ? '—' : ($state ? 'Cubierto' : 'No cubierto')),
                        TextEntry::make('case_code')->label('Caso')->placeholder('—'),
                        TextEntry::make('patient_name')->label('Paciente')->helperText(fn (InventoryStockFailure $record): ?string => $record->patient_identification)->placeholder('—'),
                        TextEntry::make('doctor_name')->label('Médico')->placeholder('—'),
                        TextEntry::make('service_order')->label('Orden de servicio')->placeholder('—'),
                        TextEntry::make('reported_by')->label('Registró')->placeholder('—'),
                        TextEntry::make('occurred_at')->label('Fecha en IntegraCorp')->dateTime('d/m/Y H:i')->placeholder('—'),
                        TextEntry::make('review_status')->label('Revisión')->formatStateUsing(fn (?string $state): string => $state === InventoryStockFailure::REVIEW_DONE ? 'Revisada' : 'Pendiente')->badge()->color(fn (?string $state): string => $state === InventoryStockFailure::REVIEW_DONE ? 'success' : 'warning')->helperText(fn (InventoryStockFailure $record): ?string => collect([$record->reviewed_by, $record->reviewed_at?->format('d/m/Y H:i')])->filter()->implode(' · ') ?: null),
                        TextEntry::make('review_notes')->label('Nota de la revisión')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(3),
                Section::make('Usuario')
                    ->description('Cajero que intentó agregar el producto al carrito.')
                    ->visible(fn (InventoryStockFailure $record): bool => $record->user_id !== null)
                    ->icon(Heroicon::UserCircle)
                    ->schema([
                        TextEntry::make('user.name')
                            ->label('Nombre')
                            ->icon(Heroicon::User),
                        TextEntry::make('user.email')
                            ->label('Correo')
                            ->icon(Heroicon::Envelope)
                            ->copyable()
                            ->copyMessage('Correo copiado'),
                    ])
                    ->columns(2),
            ]);
    }
}
