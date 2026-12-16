<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Support\Orders\MeneGrandeManualItems;
use App\Support\Orders\MeneGrandeOrderFlow;
use App\Support\Orders\MeneGrandeOrderNotifier;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Agrega productos (del catálogo o no catalogados) a un Pedido de Medicamentos de IntegraCorp que sigue
 * pendiente. Solo mientras Farmadoc no haya creado el traslado: después las líneas del traslado ya están
 * armadas y cambiar el pedido descuadraría lo que IntegraCorp aprueba.
 *
 * - Idempotente por referencia (`orders.external_additions`): repetir el envío no agrega dos veces.
 * - Con la fila del pedido bloqueada: dos envíos a la vez no se pisan ni se cruzan con «Crear traslado».
 * - Un producto que ya estaba en el pedido suma la cantidad; un no catalogado igual al existente también.
 */
final class MeneGrandeOrderAppender
{
    public const MAX_LINES = 200;

    /**
     * @param  array{reference: string, requested_by?: string|null, items?: list<array{product_id: int, quantity: int}>|null, manual_items?: list<array<string, mixed>>|null}  $data
     * @return array{order: Order, duplicate: bool, added: int}
     */
    public function append(Order $order, array $data, string $actor): array
    {
        $reference = (string) $data['reference'];
        $manual = MeneGrandeManualItems::clean($data['manual_items'] ?? []);
        $items = [];

        foreach ((array) ($data['items'] ?? []) as $item) {
            $productId = (int) $item['product_id'];
            $items[$productId] = ($items[$productId] ?? 0) + (int) $item['quantity'];
        }

        $result = DB::transaction(function () use ($order, $reference, $manual, $items, $data, $actor): array {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! MeneGrandeOrderFlow::isMeneGrandeOrder($locked)) {
                throw new HttpException(409, 'Ese pedido no es un pedido de medicamentos de IntegraCorp.');
            }

            $additions = is_array($locked->external_additions) ? $locked->external_additions : [];

            foreach ($additions as $addition) {
                if (($addition['reference'] ?? null) === $reference) {
                    return ['order' => $locked, 'duplicate' => true, 'added' => 0];
                }
            }

            if (MeneGrandeOrderFlow::hasActiveTransfer($locked)) {
                throw new HttpException(409, 'Farmadoc ya creó el traslado de este pedido: ya no se le pueden agregar productos. Cree un pedido nuevo.');
            }

            if ($locked->status !== OrderStatus::Pending || $locked->manual_resolved_at !== null) {
                throw new HttpException(409, 'El pedido ya no está pendiente: no se le pueden agregar productos. Cree un pedido nuevo.');
            }

            $existingItems = OrderItem::query()->where('order_id', $locked->getKey())->get()->keyBy(fn (OrderItem $item): int => (int) $item->product_id);
            $currentManual = MeneGrandeManualItems::clean($locked->manual_items);
            $newProducts = count(array_diff(array_keys($items), $existingItems->keys()->all()));
            $newManual = 0;

            foreach ($manual as $line) {
                $match = $this->manualIndex($currentManual, $line);

                if ($match === null) {
                    $currentManual[] = $line;
                    $newManual++;
                } else {
                    $currentManual[$match]['quantity'] = min(MeneGrandeManualItems::MAX_QUANTITY, $currentManual[$match]['quantity'] + $line['quantity']);
                }
            }

            if ($existingItems->count() + $newProducts + count($currentManual) > self::MAX_LINES) {
                throw new HttpException(422, 'El pedido no puede pasar de '.self::MAX_LINES.' líneas. Cree un pedido nuevo con el resto.');
            }

            $products = Product::query()->whereKey(array_keys($items))->get(['id', 'name', 'sku', 'barcode'])->keyBy('id');

            foreach ($items as $productId => $quantity) {
                $existing = $existingItems->get($productId);

                if ($existing instanceof OrderItem) {
                    $existing->forceFill(['quantity' => round((float) $existing->quantity + $quantity, 3)])->save();

                    continue;
                }

                $product = $products->get($productId);

                OrderItem::query()->create([
                    'order_id' => $locked->getKey(),
                    'product_id' => $productId,
                    'inventory_id' => null,
                    'quantity' => $quantity,
                    'unit_price' => 0,
                    'discount_amount' => 0,
                    'line_subtotal' => 0,
                    'tax_amount' => 0,
                    'line_total' => 0,
                    'product_name_snapshot' => $product?->name,
                    'sku_snapshot' => filled($product?->barcode) ? (string) $product->barcode : $product?->sku,
                ]);
            }

            $requestedBy = trim((string) ($data['requested_by'] ?? ''));
            $additions[] = [
                'reference' => $reference,
                'at' => now()->toIso8601String(),
                'requested_by' => $requestedBy !== '' ? mb_substr($requestedBy, 0, 200) : null,
                'items' => array_map(fn (int $productId, int $quantity): array => ['product_id' => $productId, 'quantity' => $quantity], array_keys($items), $items),
                'manual_items' => $manual,
            ];

            $locked->forceFill([
                'manual_items' => $currentManual !== [] ? $currentManual : null,
                'external_additions' => $additions,
                'updated_by' => $actor,
            ])->save();

            return ['order' => $locked, 'duplicate' => false, 'added' => count($items) + count($manual)];
        });

        if (! $result['duplicate']) {
            MeneGrandeOrderNotifier::itemsAdded($result['order'], count($items), count($manual));
        }

        return [...$result, 'order' => $result['order']->fresh(['items', 'serviceOrder']) ?? $result['order']];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $line
     */
    private function manualIndex(array $lines, array $line): ?int
    {
        $identity = fn (array $row): string => mb_strtolower(implode('|', array_map(fn (string $field): string => (string) ($row[$field] ?? ''), MeneGrandeManualItems::FIELDS)));

        foreach ($lines as $index => $existing) {
            if ($identity($existing) === $identity($line)) {
                return $index;
            }
        }

        return null;
    }
}
