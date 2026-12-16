<?php

namespace App\Support\Orders;

use App\Filament\Resources\OrderServices\OrderServiceResource;
use App\Filament\Resources\ProductTransfers\ProductTransferResource;
use App\Models\Order;
use App\Models\ProductTransfer;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisos de panel (campana) para los administradores sobre los pedidos de MENE GRANDE. Un aviso que
 * falla nunca tumba el pedido ni la aprobación: queda en el log.
 */
final class MeneGrandeOrderNotifier
{
    /**
     * @param  list<array{product_id: int, name: string, ordered: float, available: float, missing_product: bool}>  $shortLines
     */
    public static function orderReceived(Order $order, array $shortLines): void
    {
        $count = count($shortLines);
        $body = 'Pedido '.$order->order_number.' de IntegraCorp para la sucursal '.($order->delivery_recipient_name ?: 'destino').'.';

        if ($count > 0) {
            $names = array_map(
                fn (array $line): string => $line['name'].($line['missing_product'] ? ' (no existe o inactivo)' : ' (hay '.self::qty($line['available']).' de '.self::qty($line['ordered']).')'),
                array_slice($shortLines, 0, 5),
            );
            $body .= ' Tiene '.$count.' '.($count === 1 ? 'producto' : 'productos').' sin existencia suficiente en Las Delicias: '.implode('; ', $names).($count > 5 ? '; …' : '').'.';
        }

        $manual = MeneGrandeManualItems::clean($order->manual_items);

        if ($manual !== []) {
            $body .= ' Además pide '.count($manual).' '.(count($manual) === 1 ? 'producto no catalogado' : 'productos no catalogados').' (no van en el traslado): '
                .implode('; ', array_map(fn (array $line): string => MeneGrandeManualItems::label($line).' × '.$line['quantity'], array_slice($manual, 0, 5)))
                .(count($manual) > 5 ? '; …' : '').'.';
        }

        self::send(
            match (true) {
                $count > 0 => 'Pedido de medicamentos con productos sin existencia',
                $manual !== [] => 'Pedido de medicamentos con productos no catalogados',
                default => 'Nuevo pedido de medicamentos de IntegraCorp',
            },
            $body,
            $count > 0 || $manual !== [] ? 'warning' : 'info',
            'Ver orden de servicio',
            self::serviceOrderUrl($order),
        );
    }

    public static function itemsAdded(Order $order, int $products, int $manual): void
    {
        $parts = array_filter([
            $products > 0 ? $products.' '.($products === 1 ? 'producto del catálogo' : 'productos del catálogo') : null,
            $manual > 0 ? $manual.' '.($manual === 1 ? 'no catalogado' : 'no catalogados') : null,
        ]);

        self::send(
            'IntegraCorp agregó productos al pedido '.$order->order_number,
            'Se agregaron '.implode(' y ', $parts).' (fallas de inventario de '.($order->delivery_recipient_name ?: 'la sucursal destino').'). Revise el pedido antes de crear el traslado.',
            'warning',
            'Ver orden de servicio',
            self::serviceOrderUrl($order),
        );
    }

    public static function manualResolved(Order $order, string $by): void
    {
        self::send(
            'Pedido '.$order->order_number.' atendido',
            'Pedido solo con productos no catalogados, marcado como atendido por '.$by.'. IntegraCorp lo verá finalizado.',
            'success',
            'Ver orden de servicio',
            self::serviceOrderUrl($order),
        );
    }

    public static function differenceReported(ProductTransfer $transfer, string $note): void
    {
        self::send(
            'IntegraCorp reportó una diferencia en el traslado '.$transfer->code,
            'Lo enviado no coincide con lo recibido en '.($transfer->toBranch?->name ?? 'la sucursal destino').'. Vuelva el traslado a «Pendiente», corrija las líneas y póngalo otra vez «En proceso». Nota: '.mb_substr($note, 0, 400),
            'danger',
            'Ver traslado',
            self::transferUrl($transfer),
        );
    }

    public static function approved(ProductTransfer $transfer, string $approvedBy): void
    {
        self::send(
            'Traslado '.$transfer->code.' aprobado por IntegraCorp',
            'Aprobado por '.$approvedBy.'. El inventario ya se movió a '.($transfer->toBranch?->name ?? 'la sucursal destino').' y se emitió la nota de recibido.',
            'success',
            'Ver traslado',
            self::transferUrl($transfer),
        );
    }

    private static function send(string $title, string $body, string $status, string $actionLabel, ?string $url): void
    {
        try {
            $admins = User::query()->get()->filter(fn (User $user): bool => $user->isAdministrator());

            foreach ($admins as $admin) {
                $notification = Notification::make()->title($title)->body($body)->status($status);

                if ($url !== null) {
                    $notification->actions([Action::make('open')->label($actionLabel)->url($url)->markAsRead()]);
                }

                $notification->sendToDatabase($admin);
            }
        } catch (Throwable $exception) {
            Log::warning('Pedido MENE GRANDE: no se pudo guardar el aviso de panel', ['title' => $title, 'error' => $exception->getMessage()]);
        }
    }

    private static function serviceOrderUrl(Order $order): ?string
    {
        try {
            $service = $order->serviceOrder()->first();

            return $service !== null ? OrderServiceResource::getUrl('view', ['record' => $service], panel: 'farmaadmin') : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function transferUrl(ProductTransfer $transfer): ?string
    {
        try {
            return ProductTransferResource::getUrl('view', ['record' => $transfer], panel: 'farmaadmin');
        } catch (Throwable) {
            return null;
        }
    }

    private static function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',');
    }
}
