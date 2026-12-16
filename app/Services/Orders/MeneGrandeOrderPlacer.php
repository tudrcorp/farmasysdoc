<?php

namespace App\Services\Orders;

use App\Enums\ConvenioType;
use App\Enums\OrderStatus;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PartnerCompany;
use App\Models\Product;
use App\Support\Orders\MeneGrandeManualItems;
use App\Support\Orders\MeneGrandeOrderFlow;
use App\Support\Orders\MeneGrandeOrderNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Crea el Pedido de Medicamentos de IntegraCorp (reposición por traslado) con su orden de servicio.
 *
 * - El destino llega ya validado contra las sucursales visibles de la clave
 *   ({@see \App\Support\Inventory\ApiClientBranches}); el origen siempre es Las Delicias.
 * - Idempotente por número de pedido: reenviar el mismo pedido devuelve el que ya existe.
 * - Los productos sin existencia en Las Delicias SÍ entran al pedido; se avisa a los administradores.
 * - Los productos no catalogados (escritos a mano en IntegraCorp) se guardan en `manual_items`: solo
 *   informativos, no entran al traslado.
 */
final class MeneGrandeOrderPlacer
{
    public function __construct(private readonly ExternalOrderServiceLinker $serviceLinker) {}

    /**
     * @param  array{partner_company: string, client_id: int, order_number: string, notes?: string|null, requested_by?: string|null, items: list<array{product_id: int, quantity: int|float}>}  $data
     * @return array{order: Order, duplicate: bool}
     */
    public function place(array $data, string $actor, Branch $destination): array
    {
        $partner = PartnerCompany::query()->where('code', $data['partner_company'])->firstOrFail();
        $existing = $this->existing($data['order_number']);

        if ($existing !== null) {
            return $this->duplicateOf($existing, $partner, $destination);
        }

        $origin = MeneGrandeOrderFlow::origin();

        if (! $origin instanceof Branch || (int) $origin->getKey() === (int) $destination->getKey()) {
            throw new HttpException(422, 'La sucursal destino no puede ser la misma desde donde sale la mercancía.');
        }

        $items = $this->mergedItems($data['items']);
        // No catalogados: solo informativos, no entran al traslado (MeneGrandeManualItems).
        $manualItems = MeneGrandeManualItems::clean($data['manual_items'] ?? []);
        $products = Product::query()->whereKey(array_keys($items))->get(['id', 'name', 'sku', 'barcode'])->keyBy('id');

        try {
            $order = DB::transaction(function () use ($data, $partner, $destination, $items, $products, $manualItems, $actor): Order {
                $requestedBy = trim((string) ($data['requested_by'] ?? ''));
                $notes = trim((string) ($data['notes'] ?? ''));

                $order = Order::query()->create([
                    'order_number' => $data['order_number'],
                    'client_id' => $data['client_id'],
                    'branch_id' => $destination->getKey(),
                    'partner_company_id' => $partner->getKey(),
                    'partner_company_code' => $partner->code,
                    'status' => OrderStatus::Pending,
                    'fulfillment_channel' => MeneGrandeOrderFlow::CHANNEL,
                    'convenio_type' => ConvenioType::Corporate->value,
                    'convenio_partner_name' => 'IntegraCorp',
                    'convenio_reference' => $data['order_number'],
                    'delivery_recipient_name' => $destination->name,
                    'delivery_address' => $this->limit($destination->address ?? null, 255),
                    'delivery_city' => $this->limit($destination->city ?? null, 100),
                    'delivery_state' => $this->limit($destination->state ?? null, 100),
                    'subtotal' => 0,
                    'tax_total' => 0,
                    'discount_total' => 0,
                    'total' => 0,
                    'manual_items' => $manualItems !== [] ? $manualItems : null,
                    'notes' => trim('Reposición para la sucursal '.$destination->name.' (traslado desde Las Delicias).'
                        .($requestedBy !== '' ? ' Solicitado por '.$requestedBy.' en IntegraCorp.' : '')
                        .($notes !== '' ? ' Nota: '.$notes : '')),
                    'created_by' => $actor,
                    'updated_by' => $actor,
                ]);

                foreach ($items as $productId => $quantity) {
                    $product = $products->get($productId);

                    OrderItem::query()->create([
                        'order_id' => $order->getKey(),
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

                $this->serviceLinker->create($order->fresh() ?? $order, [
                    'status' => 'en-proceso',
                    'priority' => 'media',
                    'service_type' => MeneGrandeOrderFlow::SERVICE_TYPE,
                    'external_reference' => $data['order_number'],
                    'patient_name' => $destination->name,
                ], $actor);

                return $order;
            });
        } catch (QueryException $exception) {
            // Dos envíos del mismo pedido a la vez: el segundo choca con el número único y devuelve el primero.
            $existing = $this->existing($data['order_number']);

            if ($existing === null) {
                throw $exception;
            }

            return $this->duplicateOf($existing, $partner, $destination);
        }

        MeneGrandeOrderNotifier::orderReceived($order, MeneGrandeOrderFlow::shortLines($order));

        return ['order' => $order->fresh(['items', 'serviceOrder']) ?? $order, 'duplicate' => false];
    }

    private function existing(string $orderNumber): ?Order
    {
        return Order::query()->where('order_number', $orderNumber)->first();
    }

    /**
     * @return array{order: Order, duplicate: bool}
     */
    private function duplicateOf(Order $order, PartnerCompany $partner, Branch $destination): array
    {
        if (! MeneGrandeOrderFlow::isMeneGrandeOrder($order) || (int) $order->partner_company_id !== (int) $partner->getKey()) {
            throw new HttpException(409, 'Ya existe un pedido con ese número que no es un pedido de medicamentos de IntegraCorp.');
        }

        if ((int) $order->branch_id !== (int) $destination->getKey()) {
            throw new HttpException(409, 'Ya existe un pedido con ese número para otra sucursal ('.$order->delivery_recipient_name.').');
        }

        return ['order' => $order->load(['items', 'serviceOrder']), 'duplicate' => true];
    }

    /**
     * Une líneas repetidas del mismo producto.
     *
     * @param  list<array{product_id: int, quantity: int|float}>  $items
     * @return array<int, float>
     */
    private function mergedItems(array $items): array
    {
        $merged = [];

        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $merged[$productId] = round(($merged[$productId] ?? 0.0) + (float) $item['quantity'], 3);
        }

        return $merged;
    }

    private function limit(mixed $value, int $length): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
