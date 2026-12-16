<?php

namespace App\Support\Orders;

use App\Enums\OrderStatus;
use App\Enums\ProductTransferStatus;
use App\Models\Branch;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductTransfer;
use App\Support\Inventory\LasDeliciasBranch;
use App\Support\Inventory\MeneGrandeBranch;
use Illuminate\Support\Collection;

/**
 * Reglas del pedido de reposición de IntegraCorp para MENE GRANDE.
 *
 * Flujo: IntegraCorp crea el pedido (con su orden de servicio) → farmasysdoc arma el traslado
 * Las Delicias → MENE GRANDE con lo disponible → el traslado pasa a «En proceso» → IntegraCorp
 * valida lo enviado y aprueba (o reporta una diferencia) → al aprobar, farmasysdoc completa el
 * traslado y mueve el inventario.
 *
 * Estados que ve IntegraCorp: pendiente · en-proceso · diferencia · finalizado · cancelado.
 */
final class MeneGrandeOrderFlow
{
    public const CHANNEL = 'traslado-mene-grande';

    public const SERVICE_TYPE = 'reposicion-mene-grande';

    public const FLOW_PENDING = 'pendiente';

    public const FLOW_IN_PROGRESS = 'en-proceso';

    public const FLOW_DIFFERENCE = 'diferencia';

    public const FLOW_COMPLETED = 'finalizado';

    public const FLOW_CANCELLED = 'cancelado';

    public const REVIEW_DIFFERENCE = 'diferencia';

    public const LINE_OK = 'completo';

    public const LINE_PARTIAL = 'parcial';

    public const LINE_UNAVAILABLE = 'no-disponible';

    public static function isMeneGrandeOrder(?Order $order): bool
    {
        return $order instanceof Order && $order->fulfillment_channel === self::CHANNEL;
    }

    public static function isLinkedTransfer(ProductTransfer $transfer): bool
    {
        return $transfer->order_id !== null;
    }

    public static function origin(): ?Branch
    {
        return LasDeliciasBranch::resolve();
    }

    /**
     * Sucursal MENE GRANDE (destino histórico). Los pedidos nuevos guardan su destino en `branch_id`:
     * usar {@see self::destinationFor()}.
     */
    public static function destination(): ?Branch
    {
        return MeneGrandeBranch::resolve();
    }

    /**
     * Sucursal a la que va el pedido (la que IntegraCorp eligió), si sigue activa.
     */
    public static function destinationFor(Order $order): ?Branch
    {
        if ($order->branch_id === null) {
            return null;
        }

        return Branch::query()->whereKey($order->branch_id)->where('is_active', true)->first();
    }

    /**
     * Traslado vigente del pedido: el último que no está cancelado; si todos lo están, el último.
     */
    public static function currentTransfer(Order $order): ?ProductTransfer
    {
        $transfers = $order->relationLoaded('productTransfers')
            ? $order->productTransfers->sortByDesc('id')->values()
            : $order->productTransfers()->orderByDesc('id')->get();

        return $transfers->first(fn (ProductTransfer $transfer): bool => $transfer->status !== ProductTransferStatus::Cancelled)
            ?? $transfers->first();
    }

    public static function hasActiveTransfer(Order $order): bool
    {
        return $order->productTransfers()
            ->where('status', '!=', ProductTransferStatus::Cancelled->value)
            ->exists();
    }

    /**
     * Huella de las líneas del traslado: si alguien edita el traslado, cambia y la aprobación de
     * IntegraCorp (hecha sobre la huella anterior) se rechaza.
     */
    public static function fingerprint(ProductTransfer $transfer): string
    {
        $lines = [];

        foreach ($transfer->items()->get(['product_id', 'quantity']) as $item) {
            $productId = (int) $item->product_id;
            $lines[$productId] = round(($lines[$productId] ?? 0.0) + (float) $item->quantity, 3);
        }

        ksort($lines);

        $parts = [];
        foreach ($lines as $productId => $quantity) {
            $parts[] = $productId.':'.number_format($quantity, 3, '.', '');
        }

        return hash('sha256', $transfer->getKey().'|'.implode(';', $parts));
    }

    /**
     * Estado del pedido para IntegraCorp. Sin traslado, un pedido solo con no catalogados que el
     * analista marcó como atendido queda finalizado; lo demás sale del traslado.
     */
    public static function orderFlowStatus(Order $order, ?ProductTransfer $transfer, ?string $fingerprint = null): string
    {
        if (! $transfer instanceof ProductTransfer && $order->manual_resolved_at !== null) {
            return self::FLOW_COMPLETED;
        }

        return self::flowStatus($transfer, $fingerprint);
    }

    /**
     * Pedido sin productos del catálogo (solo no catalogados): no tiene nada que trasladar.
     */
    public static function isManualOnly(Order $order): bool
    {
        return MeneGrandeManualItems::clean($order->manual_items) !== []
            && ! $order->items()->exists();
    }

    public static function flowStatus(?ProductTransfer $transfer, ?string $fingerprint = null): string
    {
        if (! $transfer instanceof ProductTransfer) {
            return self::FLOW_PENDING;
        }

        return match ($transfer->status) {
            ProductTransferStatus::Completed => self::FLOW_COMPLETED,
            ProductTransferStatus::Cancelled => self::FLOW_CANCELLED,
            ProductTransferStatus::InProgress => self::differenceIsCurrent($transfer, $fingerprint ?? self::fingerprint($transfer))
                ? self::FLOW_DIFFERENCE
                : self::FLOW_IN_PROGRESS,
            default => self::FLOW_PENDING,
        };
    }

    public static function differenceIsCurrent(ProductTransfer $transfer, string $fingerprint): bool
    {
        return $transfer->partner_review_status === self::REVIEW_DIFFERENCE
            && $transfer->partner_review_fingerprint === $fingerprint;
    }

    /**
     * Disponible por producto en una sucursal (existencia menos reservado, nunca negativo).
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    public static function availableAt(?Branch $branch, array $productIds): array
    {
        if (! $branch instanceof Branch || $productIds === []) {
            return [];
        }

        return Inventory::query()
            ->where('branch_id', $branch->getKey())
            ->whereIn('product_id', array_values(array_unique($productIds)))
            ->get(['product_id', 'quantity', 'reserved_quantity'])
            ->mapWithKeys(fn (Inventory $row): array => [
                (int) $row->product_id => max(0.0, round((float) $row->quantity - (float) $row->reserved_quantity, 3)),
            ])
            ->all();
    }

    /**
     * Líneas del pedido que hoy no se pueden surtir completas desde Las Delicias.
     *
     * @return list<array{product_id: int, name: string, ordered: float, available: float, missing_product: bool}>
     */
    public static function shortLines(Order $order): array
    {
        $order->loadMissing('items.product');
        $items = $order->items;
        $available = self::availableAt(self::origin(), $items->pluck('product_id')->map(fn ($id): int => (int) $id)->all());
        $short = [];

        foreach (self::groupedItems($items) as $productId => $row) {
            $stock = $available[$productId] ?? 0.0;
            $missing = $row['product'] === null || ! (bool) $row['product']->is_active;

            if ($missing || $stock + 0.0001 < $row['quantity']) {
                $short[] = [
                    'product_id' => $productId,
                    'name' => $row['name'],
                    'ordered' => $row['quantity'],
                    'available' => $missing ? 0.0 : $stock,
                    'missing_product' => $missing,
                ];
            }
        }

        return $short;
    }

    /**
     * Pedido contra traslado, por producto.
     *
     * @return list<array{product_id: int, name: string, code: string|null, ordered: float, transferred: float, status: string}>
     */
    public static function comparison(Order $order, ?ProductTransfer $transfer): array
    {
        $order->loadMissing('items.product');
        $sent = [];

        if ($transfer instanceof ProductTransfer) {
            foreach ($transfer->items()->get(['product_id', 'quantity']) as $item) {
                $sent[(int) $item->product_id] = round(($sent[(int) $item->product_id] ?? 0.0) + (float) $item->quantity, 3);
            }
        }

        $rows = [];

        foreach (self::groupedItems($order->items) as $productId => $row) {
            $transferred = $sent[$productId] ?? 0.0;
            unset($sent[$productId]);

            $rows[] = [
                'product_id' => $productId,
                'name' => $row['name'],
                'code' => $row['code'],
                'ordered' => $row['quantity'],
                'transferred' => $transferred,
                'status' => match (true) {
                    $transferred <= 0 => self::LINE_UNAVAILABLE,
                    $transferred + 0.0001 < $row['quantity'] => self::LINE_PARTIAL,
                    default => self::LINE_OK,
                },
            ];
        }

        // Productos que alguien agregó al traslado sin estar en el pedido: se muestran para que IntegraCorp los vea.
        if ($sent !== []) {
            $names = Product::query()->whereKey(array_keys($sent))->get(['id', 'name', 'barcode'])->keyBy('id');

            foreach ($sent as $productId => $quantity) {
                $product = $names->get($productId);
                $rows[] = [
                    'product_id' => $productId,
                    'name' => (string) ($product?->name ?? 'Producto #'.$productId),
                    'code' => filled($product?->barcode) ? (string) $product->barcode : '000'.$productId,
                    'ordered' => 0.0,
                    'transferred' => $quantity,
                    'status' => self::LINE_PARTIAL,
                ];
            }
        }

        return $rows;
    }

    /**
     * Mantiene el estado del pedido al día con su traslado.
     */
    public static function syncOrderStatus(ProductTransfer $transfer): void
    {
        $order = Order::query()->find($transfer->order_id);

        if (! self::isMeneGrandeOrder($order)) {
            return;
        }

        $current = self::currentTransfer($order);

        $target = match ($current?->status) {
            ProductTransferStatus::InProgress => OrderStatus::InProgress,
            ProductTransferStatus::Completed => OrderStatus::Completed,
            default => OrderStatus::Pending,
        };

        if ($order->status !== $target) {
            $order->forceFill(['status' => $target, 'updated_by' => 'sistema:traslado-mene-grande'])->save();
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return array<int, array{name: string, code: string|null, quantity: float, product: Product|null}>
     */
    private static function groupedItems(Collection $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            $productId = (int) $item->product_id;
            $product = $item->product;

            if (! isset($rows[$productId])) {
                $rows[$productId] = [
                    'name' => filled($item->product_name_snapshot) ? (string) $item->product_name_snapshot : (string) ($product?->name ?? 'Producto #'.$productId),
                    'code' => filled($product?->barcode) ? (string) $product->barcode : '000'.$productId,
                    'quantity' => 0.0,
                    'product' => $product,
                ];
            }

            $rows[$productId]['quantity'] = round($rows[$productId]['quantity'] + (float) $item->quantity, 3);
        }

        return $rows;
    }
}
