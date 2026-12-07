<?php

namespace App\Filament\Resources\ProductTransfers\Schemas;

use App\Enums\ProductTransferStatus;
use App\Filament\Resources\Sales\SaleResource;
use App\Models\ProductTransfer;
use App\Models\ProductTransferDocument;
use App\Models\ProductTransferItem;
use App\Support\Orders\MeneGrandeOrderFlow;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ProductTransferInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Identificación')
                    ->icon(Heroicon::Hashtag)
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('code')
                                    ->label('Código')
                                    ->copyable()
                                    ->icon(Heroicon::QrCode),
                                TextEntry::make('status')
                                    ->label('Estado')
                                    ->badge()
                                    ->formatStateUsing(fn (mixed $state): string => ProductTransferStatus::labelForStored(
                                        $state instanceof ProductTransferStatus ? $state : (filled($state) ? (string) $state : null),
                                    ))
                                    ->color(fn (mixed $state): string => ProductTransferStatus::filamentColorForStored(
                                        $state instanceof ProductTransferStatus ? $state : (filled($state) ? (string) $state : null),
                                    )),
                                TextEntry::make('transfer_type')
                                    ->label('Tipo')
                                    ->formatStateUsing(fn (?string $state): string => match (strtolower((string) $state)) {
                                        'internal' => 'Interno',
                                        'external' => 'Externo',
                                        'adjustment' => 'Ajuste',
                                        default => (string) $state,
                                    }),
                                TextEntry::make('deliveryUser.name')
                                    ->label('Delivery que tomó el traslado')
                                    ->placeholder('—')
                                    ->visible(fn (ProductTransfer $record): bool => filled($record->delivery_user_id)),
                                TextEntry::make('deliveryUser.email')
                                    ->label('Correo delivery')
                                    ->placeholder('—')
                                    ->visible(fn (ProductTransfer $record): bool => filled($record->delivery_user_id)),
                                TextEntry::make('in_progress_at')
                                    ->label('Paso a «En proceso»')
                                    ->dateTime('d/m/Y H:i')
                                    ->placeholder('—')
                                    ->visible(fn (ProductTransfer $record): bool => filled($record->in_progress_at)),
                                TextEntry::make('total_transfer_cost')
                                    ->label('Costo total (traslado)')
                                    ->money('USD')
                                    ->placeholder('—')
                                    ->visible(fn (ProductTransfer $record): bool => ProductTransferStatus::isCompletedValue($record->status)),
                            ]),
                    ]),
                Section::make('Traslado solicitado desde IntegraCorp')
                    ->icon(Heroicon::BuildingOffice2)
                    ->description('Un analista de IntegraCorp pidió mover este inventario entre sucursales TDG. Para aprobarlo, páselo a «En proceso» y luego a «Completado» (ahí se mueve el inventario). Para rechazarlo, cámbielo a «Cancelado». IntegraCorp ve el estado automáticamente.')
                    ->visible(fn (ProductTransfer $record): bool => $record->isIntegraCorpBranchTransfer())
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('external_reference')
                                    ->label('Número en IntegraCorp')
                                    ->copyable()
                                    ->icon(Heroicon::Hashtag),
                                TextEntry::make('external_requested_by')
                                    ->label('Solicitado por')
                                    ->placeholder('—')
                                    ->icon(Heroicon::UserCircle),
                                TextEntry::make('delivery_notes')
                                    ->label('Detalle')
                                    ->placeholder('—')
                                    ->columnSpanFull(),
                            ]),
                    ]),
                Section::make('Pedido de medicamentos de IntegraCorp')
                    ->icon(Heroicon::BuildingStorefront)
                    ->description('Este traslado surte un pedido de reposición. Lo completa IntegraCorp cuando aprueba lo recibido; si reporta una diferencia, vuelva el traslado a «Pendiente», corrija las líneas y póngalo otra vez «En proceso»: se emite una nueva nota de entrega y IntegraCorp lo vuelve a validar.')
                    ->visible(fn (ProductTransfer $record): bool => $record->order_id !== null)
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('order.order_number')
                                    ->label('Pedido')
                                    ->copyable()
                                    ->icon(Heroicon::ClipboardDocumentList),
                                TextEntry::make('partner_flow_status')
                                    ->label('Revisión de IntegraCorp')
                                    ->state(fn (ProductTransfer $record): string => match (true) {
                                        $record->partner_approved_at !== null => 'Aprobado por '.($record->partner_approved_by ?? 'IntegraCorp').' el '.$record->partner_approved_at->format('d/m/Y H:i'),
                                        MeneGrandeOrderFlow::differenceIsCurrent($record, MeneGrandeOrderFlow::fingerprint($record)) => 'Diferencia reportada: vuelva a «Pendiente» y corrija las líneas',
                                        $record->partner_review_status === MeneGrandeOrderFlow::REVIEW_DIFFERENCE => 'Líneas corregidas: esperando nueva validación',
                                        $record->status === ProductTransferStatus::InProgress => 'Esperando validación de IntegraCorp',
                                        default => 'Se valida cuando el traslado esté «En proceso»',
                                    })
                                    ->badge()
                                    ->color(fn (ProductTransfer $record): string => match (true) {
                                        $record->partner_approved_at !== null => 'success',
                                        $record->partner_review_status === MeneGrandeOrderFlow::REVIEW_DIFFERENCE => 'danger',
                                        default => 'warning',
                                    }),
                                TextEntry::make('partner_review_note')
                                    ->label('Diferencia reportada')
                                    ->visible(fn (ProductTransfer $record): bool => $record->partner_review_status === MeneGrandeOrderFlow::REVIEW_DIFFERENCE && filled($record->partner_review_note))
                                    ->helperText(fn (ProductTransfer $record): ?string => $record->partner_reviewed_at !== null
                                        ? 'Por '.($record->partner_reviewed_by ?? 'IntegraCorp').' el '.$record->partner_reviewed_at->format('d/m/Y H:i')
                                        : null)
                                    ->columnSpanFull(),
                                TextEntry::make('mene_grande_documents')
                                    ->label('Notas emitidas')
                                    ->state(fn (ProductTransfer $record): string => self::documentsHtml($record))
                                    ->html()
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('Sucursales')
                    ->icon(Heroicon::ArrowsRightLeft)
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('fromBranch.name')
                                    ->label('Origen'),
                                TextEntry::make('toBranch.name')
                                    ->label('Destino'),
                            ]),
                    ]),
                Section::make('Productos')
                    ->icon(Heroicon::Cube)
                    ->extraAttributes([
                        'class' => 'fi-ios-transfer-items-section',
                    ])
                    ->schema([
                        SchemaView::make('filament.infolists.components.product-transfer-items-ios')
                            ->columnSpanFull()
                            ->viewData(fn (ProductTransfer $record): array => [
                                'rows' => self::buildIosProductRows($record),
                            ]),
                    ]),
                Section::make('Auditoría')
                    ->icon(Heroicon::UserCircle)
                    ->schema([
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('created_by')
                                    ->label('Registrado por'),
                                TextEntry::make('created_at')
                                    ->label('Fecha de registro')
                                    ->dateTime('d/m/Y H:i'),
                                TextEntry::make('completed_by')
                                    ->label('Completado por')
                                    ->placeholder('—'),
                                TextEntry::make('completed_at')
                                    ->label('Fecha de completado')
                                    ->dateTime('d/m/Y H:i')
                                    ->placeholder('—'),
                                TextEntry::make('updated_by')
                                    ->label('Última edición por'),
                                TextEntry::make('updated_at')
                                    ->label('Última edición')
                                    ->dateTime('d/m/Y H:i'),
                            ]),
                    ]),
                Section::make('Venta interna (emisora)')
                    ->description('Venta a valor de costo generada al completar el traslado en la sucursal de origen.')
                    ->icon(Heroicon::Banknotes)
                    ->visible(fn (ProductTransfer $record): bool => filled($record->sale_id))
                    ->schema([
                        TextEntry::make('sale.sale_number')
                            ->label('Número de venta')
                            ->url(fn (ProductTransfer $record): ?string => $record->sale_id !== null
                                ? SaleResource::getUrl('view', ['record' => $record->sale_id], isAbsolute: false)
                                : null)
                            ->openUrlInNewTab()
                            ->placeholder('—'),
                        TextEntry::make('sale.total')
                            ->label('Total venta (costo)')
                            ->money('USD')
                            ->placeholder('—'),
                    ]),
            ]);
    }

    /**
     * @return list<array{name: string, meta: string, quantity: string}>
     */
    private static function buildIosProductRows(ProductTransfer $record): array
    {
        return $record->items()
            ->with('product')
            ->orderBy('id')
            ->get()
            ->map(function (ProductTransferItem $item): array {
                $product = $item->product;
                $name = filled($product?->name) ? (string) $product->name : 'Producto sin nombre';
                $meta = filled($product?->barcode)
                    ? (string) $product->barcode
                    : (filled($product?->sku) ? (string) $product->sku : '—');

                return [
                    'name' => $name,
                    'meta' => $meta,
                    'quantity' => self::formatItemQuantity($item->quantity),
                ];
            })
            ->all();
    }

    private static function formatItemQuantity(mixed $state): string
    {
        if (! is_numeric($state)) {
            return '—';
        }

        return rtrim(rtrim(number_format((float) $state, 3, ',', '.'), '0'), ',');
    }

    private static function documentsHtml(ProductTransfer $record): string
    {
        $documents = $record->documents()->orderBy('id')->get();

        if ($documents->isEmpty()) {
            return '<span style="color: rgb(107 114 128)">La nota de entrega se emite al pasar a «En proceso» y la de recibido cuando IntegraCorp aprueba.</span>';
        }

        return $documents->map(function (ProductTransferDocument $document): string {
            $url = e(route('product-transfer-documents.pdf', ['document' => $document->getKey()]));
            $state = $document->isActive()
                ? '<span style="color: rgb(22 163 74); font-weight: 600">Vigente</span>'
                : '<span style="color: rgb(220 38 38); font-weight: 600">Anulada</span>'.($document->void_reason ? ' · '.e($document->void_reason) : '');

            return '<div style="margin-bottom: .25rem"><a href="'.$url.'" target="_blank" rel="noopener" style="text-decoration: underline; font-weight: 600">'
                .e($document->title().' '.$document->number).'</a> · '.e($document->issued_at?->format('d/m/Y H:i') ?? '').' · '.$state.'</div>';
        })->implode('');
    }
}
