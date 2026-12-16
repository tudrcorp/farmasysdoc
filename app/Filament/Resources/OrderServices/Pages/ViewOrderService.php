<?php

namespace App\Filament\Resources\OrderServices\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Actions\DownloadPartnerReceiptAction;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ReviewOrderAcceptance;
use App\Filament\Resources\OrderServices\OrderServiceResource;
use App\Filament\Resources\ProductTransfers\ProductTransferResource;
use App\Models\Order;
use App\Models\OrderService;
use App\Models\ProductTransfer;
use App\Models\User;
use App\Services\Inventory\MeneGrandeTransferBuilder;
use App\Services\Orders\OrderAcceptanceService;
use App\Services\Orders\PartnerOrderReceiptSync;
use App\Support\Orders\MeneGrandeOrderFlow;
use App\Support\Orders\MeneGrandeOrderNotifier;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ViewOrderService extends ViewRecord
{
    protected static string $resource = OrderServiceResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $service = $this->getRecord();

        if ($service instanceof OrderService && $service->order instanceof Order) {
            if (MeneGrandeOrderFlow::isMeneGrandeOrder($service->order)) {
                $this->warnAboutShortLines($service->order);

                return;
            }

            app(PartnerOrderReceiptSync::class)->refreshOrder($service->order);
        }
    }

    public function getSubheading(): string|Htmlable|null
    {
        $order = $this->meneGrandeOrder();

        if ($order === null) {
            return null;
        }

        $transfer = MeneGrandeOrderFlow::currentTransfer($order);

        return 'Pedido de medicamentos de IntegraCorp para '.($order->delivery_recipient_name ?: 'la sucursal destino').'. '.match (true) {
            $transfer === null => 'Falta crear el traslado desde Las Delicias.',
            default => 'Traslado '.$transfer->code.': '.$transfer->status?->label().'.',
        };
    }

    private function meneGrandeOrder(): ?Order
    {
        $service = $this->getRecord();
        $order = $service instanceof OrderService ? $service->order : null;

        return MeneGrandeOrderFlow::isMeneGrandeOrder($order) ? $order : null;
    }

    private function warnAboutShortLines(Order $order): void
    {
        if (MeneGrandeOrderFlow::hasActiveTransfer($order)) {
            return;
        }

        $short = MeneGrandeOrderFlow::shortLines($order);

        if ($short === []) {
            return;
        }

        $list = implode('; ', array_map(
            fn (array $line): string => $line['name'].($line['missing_product'] ? ' (no existe o inactivo)' : ' (disponible '.rtrim(rtrim(number_format($line['available'], 3, ',', '.'), '0'), ',').')'),
            array_slice($short, 0, 8),
        ));

        Notification::make()
            ->title(count($short) === 1 ? 'Este pedido tiene 1 producto sin existencia suficiente' : 'Este pedido tiene '.count($short).' productos sin existencia suficiente')
            ->body('En Las Delicias: '.$list.(count($short) > 8 ? '; …' : '').'. Al crear el traslado solo viaja lo disponible y el resto queda como «no disponible» para IntegraCorp.')
            ->warning()
            ->persistent()
            ->send();
    }

    private function createMeneGrandeTransferAction(): Action
    {
        return Action::make('createMeneGrandeTransfer')
            ->label(fn (): string => 'Crear traslado a '.($this->meneGrandeOrder()?->delivery_recipient_name ?: 'la sucursal destino'))
            ->icon(Heroicon::ArrowsRightLeft)
            ->color('warning')
            ->visible(fn (): bool => ($order = $this->meneGrandeOrder()) !== null
                && ! MeneGrandeOrderFlow::hasActiveTransfer($order)
                && ! MeneGrandeOrderFlow::isManualOnly($order)
                && MeneGrandeTransferBuilder::canBuild(Auth::user()))
            ->modalHeading(fn (): string => 'Crear traslado a '.($this->meneGrandeOrder()?->delivery_recipient_name ?: 'la sucursal destino'))
            ->modalDescription('Se arma con los productos del pedido y lo disponible hoy en Las Delicias. Revise las líneas antes de crearlo.')
            ->modalContent(function () {
                $order = $this->meneGrandeOrder();

                return view('filament.order-services.mene-grande-transfer-preview', [
                    'lines' => $order !== null ? app(MeneGrandeTransferBuilder::class)->preview($order) : [],
                    'origin' => MeneGrandeOrderFlow::origin()?->name ?? 'Las Delicias',
                    'destination' => ($order !== null ? MeneGrandeOrderFlow::destinationFor($order)?->name : null) ?? ($order?->delivery_recipient_name ?: 'la sucursal destino'),
                ]);
            })
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Crear traslado')
            ->action(function (): void {
                $order = $this->meneGrandeOrder();
                $user = Auth::user();

                if ($order === null || ! $user instanceof User) {
                    return;
                }

                try {
                    $transfer = app(MeneGrandeTransferBuilder::class)->create($order, $user);
                } catch (ValidationException $exception) {
                    $message = collect($exception->errors())->flatten()->first();

                    Notification::make()
                        ->title('No se creó el traslado')
                        ->body(is_string($message) ? $message : 'Revise el pedido e intente de nuevo.')
                        ->danger()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Traslado '.$transfer->code.' creado')
                    ->body('Queda Pendiente. Cuando salga de Las Delicias (En proceso), IntegraCorp podrá validarlo y aprobarlo.')
                    ->success()
                    ->send();

                $this->redirect(ProductTransferResource::getUrl('view', ['record' => $transfer]));
            });
    }

    /**
     * Pedido solo con productos no catalogados: no hay traslado que crear. El analista los gestiona
     * aparte y lo marca como atendido; así queda finalizado aquí y en IntegraCorp.
     */
    private function resolveManualOnlyOrderAction(): Action
    {
        return Action::make('resolveManualOnlyOrder')
            ->label('Marcar pedido como atendido')
            ->icon(Heroicon::CheckBadge)
            ->color('success')
            ->visible(fn (): bool => ($order = $this->meneGrandeOrder()) !== null
                && $order->manual_resolved_at === null
                && ! MeneGrandeOrderFlow::hasActiveTransfer($order)
                && MeneGrandeOrderFlow::isManualOnly($order)
                && MeneGrandeTransferBuilder::canBuild(Auth::user()))
            ->modalHeading('Marcar pedido como atendido')
            ->modalDescription('Este pedido solo tiene productos no catalogados: no lleva traslado. Indique cómo se gestionaron; IntegraCorp lo verá finalizado.')
            ->schema([
                Textarea::make('note')
                    ->label('¿Cómo se atendió?')
                    ->placeholder('Ej.: se compraron al proveedor X y se enviaron a la sucursal el 16/12')
                    ->required()
                    ->minLength(5)
                    ->maxLength(1000),
            ])
            ->modalSubmitActionLabel('Marcar como atendido')
            ->action(function (array $data): void {
                $user = Auth::user();
                $order = $this->meneGrandeOrder();

                if ($order === null || ! MeneGrandeTransferBuilder::canBuild($user)) {
                    return;
                }

                $by = $user instanceof User ? (string) ($user->name ?: $user->email) : 'Farmadoc';
                $resolved = DB::transaction(function () use ($order, $data, $by): bool {
                    $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->first();

                    if (! $locked instanceof Order || $locked->manual_resolved_at !== null || MeneGrandeOrderFlow::hasActiveTransfer($locked) || ! MeneGrandeOrderFlow::isManualOnly($locked)) {
                        return false;
                    }

                    $locked->forceFill([
                        'status' => OrderStatus::Completed,
                        'manual_resolved_at' => now(),
                        'manual_resolved_by' => mb_substr($by, 0, 200),
                        'manual_resolution_note' => mb_substr(trim((string) $data['note']), 0, 1000),
                        'updated_by' => mb_substr($by, 0, 200),
                    ])->save();

                    return true;
                });

                if (! $resolved) {
                    Notification::make()->title('No se pudo marcar')->body('El pedido cambió: recargue la página.')->warning()->send();

                    return;
                }

                MeneGrandeOrderNotifier::manualResolved($order, $by);
                Notification::make()->title('Pedido atendido')->body('IntegraCorp lo verá finalizado en su próxima consulta.')->success()->send();
                $this->refreshFormData([]);
            });
    }

    private function viewMeneGrandeTransferAction(): Action
    {
        return Action::make('viewMeneGrandeTransfer')
            ->label('Ver traslado')
            ->icon(Heroicon::Truck)
            ->color('gray')
            ->visible(fn (): bool => ($order = $this->meneGrandeOrder()) !== null && MeneGrandeOrderFlow::currentTransfer($order) instanceof ProductTransfer)
            ->url(function (): ?string {
                $order = $this->meneGrandeOrder();
                $transfer = $order !== null ? MeneGrandeOrderFlow::currentTransfer($order) : null;

                return $transfer instanceof ProductTransfer ? ProductTransferResource::getUrl('view', ['record' => $transfer]) : null;
            });
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->createMeneGrandeTransferAction(),
            $this->resolveManualOnlyOrderAction(),
            $this->viewMeneGrandeTransferAction(),
            Action::make('reviewAcceptance')
                ->label('Ver detalle del Pedido')
                ->icon(Heroicon::ClipboardDocumentList)
                ->color('primary')
                ->visible(function (): bool {
                    $service = $this->getRecord();

                    if (! $service instanceof OrderService || $service->order_id === null) {
                        return false;
                    }

                    $order = $service->order;

                    return $order instanceof Order && ! MeneGrandeOrderFlow::isMeneGrandeOrder($order) && ReviewOrderAcceptance::canOpen($order);
                })
                ->url(function (): string {
                    $service = $this->getRecord();

                    return OrderResource::getUrl('acceptance', ['record' => $service instanceof OrderService ? $service->order_id : null]);
                }),
            DownloadPartnerReceiptAction::make(),
            Action::make('authorizeShipment')
                ->label('Autorizar envío')
                ->icon(Heroicon::Truck)
                ->color('success')
                ->visible(function (): bool {
                    $service = $this->getRecord();
                    $order = $service instanceof OrderService ? $service->order : null;

                    return $order instanceof Order && $order->status === OrderStatus::Accepted;
                })
                ->requiresConfirmation()
                ->modalHeading('Autorizar envío')
                ->modalDescription('El pedido pasará a Enviado. El aliado verá este estatus y quién autorizó el envío.')
                ->modalSubmitActionLabel('Autorizar envío')
                ->action(function (): void {
                    $service = $this->getRecord();
                    $order = $service instanceof OrderService ? $service->order : null;
                    $user = Auth::user();

                    if (! $order instanceof Order || ! $user instanceof User) {
                        return;
                    }

                    try {
                        app(OrderAcceptanceService::class)->authorizeShipment($order, $user);
                    } catch (ValidationException $exception) {
                        $message = collect($exception->errors())->flatten()->first();

                        Notification::make()
                            ->title('No se pudo autorizar el envío')
                            ->body(is_string($message) ? $message : 'Revise el estado del pedido e intente de nuevo.')
                            ->danger()
                            ->send();

                        return;
                    }

                    $order->refresh();
                    $service->unsetRelation('order');
                    $service->setRelation('order', $order);

                    Notification::make()
                        ->title('Envío autorizado')
                        ->body('El aliado ya ve el pedido como Enviado y quién autorizó el envío.')
                        ->success()
                        ->send();
                }),
            Action::make('back')
                ->label('Volver')
                ->icon(Heroicon::ArrowLeft)
                ->color('gray')
                ->extraAttributes([
                    'class' => 'farmadoc-ios-action farmadoc-ios-action--gray',
                ])
                ->url(route('filament.farmaadmin.resources.order-services.index')),
        ];
    }
}
