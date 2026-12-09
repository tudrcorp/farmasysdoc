<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\Product;
use App\Support\Finance\DefaultVatRate;
use App\Support\Inventory\ApiClientBranches;
use App\Support\Inventory\InventoryStockHealth;
use App\Support\Sales\ProductUnitPricingForBranch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Inventario TDG: existencias de una sucursal visible para la clave (`?branch_id=`; ver
 * {@see ApiClientBranches}) para IntegraCorp, con el costo de la fila y el
 * precio que se cobra en caja (el mismo de {@see ProductUnitPricingForBranch::resolve()}: precio
 * especial de la sucursal → precio directo → precio calculado), todo en USD. No expone datos de
 * auditoría interna. Exige el permiso {@see \App\Enums\ApiClientAbility::MeneGrandeInventory} en el
 * cliente API; quién ve los costos lo decide IntegraCorp con un permiso propio.
 */
class ExternalMeneGrandeInventoryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $resolved = ApiClientBranches::resolve($client, $request->query('branch_id'), forOrders: false);
        $branch = $resolved['branch'];

        if ($branch === null) {
            return $this->json(['message' => $resolved['message']], $resolved['status']);
        }

        $data = [];

        Inventory::query()
            ->select([
                'id', 'branch_id', 'product_id', 'product_category_id', 'quantity', 'reserved_quantity',
                'reorder_point', 'minimum_stock', 'maximum_stock', 'storage_location', 'allow_negative_stock',
                'active_ingredient', 'concentration', 'presentation_type', 'last_movement_at',
                'last_stock_take_at', 'updated_at', 'cost_price', 'cost_plus_vat', 'final_price_without_vat',
                'final_price_with_vat', 'branch_special_price',
            ])
            ->where('branch_id', $branch->id)
            ->with([
                'product:id,name,barcode,is_active,product_category_id,applies_vat,sale_price,direct_price,cost_price,express_branch_prices,active_ingredient',
                'product.productCategory:id,name',
                'productCategory:id,name',
            ])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$data, $branch): void {
                foreach ($rows as $inventory) {
                    $data[] = $this->row($inventory, (int) $branch->id);
                }
            });

        return $this->json([
            'branch' => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
                'city' => $branch->city,
                'state' => $branch->state,
            ],
            'generated_at' => now()->toIso8601String(),
            'currency' => 'USD',
            'count' => count($data),
            'data' => $data,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Inventory $inventory, int $branchId): array
    {
        $product = $inventory->product;
        $ingredients = $this->ingredients($inventory->active_ingredient);

        // La ficha de inventario de la sucursal suele venir vacía: el principio activo vive en el producto.
        if ($ingredients === [] && $product !== null) {
            $ingredients = $this->ingredients($product->active_ingredient);
        }

        return [
            'inventory_id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'code' => filled($product?->barcode) ? (string) $product->barcode : '000'.$inventory->product_id,
            'name' => $product?->name,
            'product_is_active' => $product !== null ? (bool) $product->is_active : null,
            'category' => $inventory->productCategory?->name,
            'presentation_type' => $inventory->presentation_type,
            'concentration' => $inventory->concentration,
            'active_ingredients' => $ingredients,
            'stock_status' => InventoryStockHealth::key($inventory),
            'stock_status_label' => InventoryStockHealth::label($inventory),
            'quantity' => (float) $inventory->quantity,
            'available_quantity' => (float) $inventory->available_quantity,
            'reserved_quantity' => (float) $inventory->reserved_quantity,
            'reorder_point' => $inventory->reorder_point !== null ? (float) $inventory->reorder_point : null,
            'minimum_stock' => $inventory->minimum_stock !== null ? (float) $inventory->minimum_stock : null,
            'maximum_stock' => $inventory->maximum_stock !== null ? (float) $inventory->maximum_stock : null,
            'storage_location' => $inventory->storage_location,
            'allow_negative_stock' => (bool) $inventory->allow_negative_stock,
            'last_movement_at' => $inventory->last_movement_at?->toIso8601String(),
            'last_stock_take_at' => $inventory->last_stock_take_at?->toIso8601String(),
            'updated_at' => $inventory->updated_at?->toIso8601String(),
            ...$this->pricing($inventory, $branchId),
        ];
    }

    /**
     * Costo de la fila y precio de venta que se cobra hoy en la sucursal. Si el cálculo falla para un
     * producto, ese producto sale sin montos en lugar de tumbar todo el inventario.
     *
     * @return array{cost_price: float|null, cost_with_vat: float|null, sale_price: float|null, sale_price_with_vat: float|null, applies_vat: bool|null, price_source: string|null}
     */
    private function pricing(Inventory $inventory, int $branchId): array
    {
        $product = $inventory->product;
        $empty = ['cost_price' => null, 'cost_with_vat' => null, 'sale_price' => null, 'sale_price_with_vat' => null, 'applies_vat' => null, 'price_source' => null];

        if ($product === null) {
            return $empty;
        }

        try {
            $price = ProductUnitPricingForBranch::resolve($product, $branchId, $inventory);
        } catch (Throwable $exception) {
            report($exception);

            return $empty;
        }

        $directPrice = $product->getAttribute('direct_price');
        [$cost, $costWithVat] = $this->cost($inventory, $product);

        return [
            'cost_price' => $cost,
            'cost_with_vat' => $costWithVat,
            'sale_price' => round(max(0.0, (float) $price['unit_net']), 2),
            'sale_price_with_vat' => round(max(0.0, (float) $price['unit_final']), 2),
            'applies_vat' => (bool) $price['applies_vat'],
            'price_source' => match (true) {
                $inventory->branchSpecialPriceAmount() !== null => 'special',
                $directPrice !== null && $directPrice !== '' => 'direct',
                default => 'calculated',
            },
        ];
    }

    /**
     * Costo unitario sin IVA y con IVA. La fila de la sucursal manda; si aún no tiene costo (filas
     * creadas por traslado antes de tomar la foto financiera), se usa el costo de la ficha del producto,
     * igual que el precio cae al precio de lista.
     *
     * @return array{0: float|null, 1: float|null}
     */
    private function cost(Inventory $inventory, Product $product): array
    {
        $rowCost = round(max(0.0, (float) ($inventory->cost_price ?? 0)), 4);

        if ($rowCost > 0.0) {
            $rowWithVat = round(max(0.0, (float) ($inventory->cost_plus_vat ?? 0)), 4);

            return [$rowCost, $rowWithVat > 0.0 ? $rowWithVat : $rowCost];
        }

        $raw = $product->getAttribute('cost_price');

        if ($raw === null || $raw === '') {
            return [null, null];
        }

        $productCost = round(max(0.0, (float) $raw), 4);
        $vatRate = $product->applies_vat ? max(0.0, DefaultVatRate::percent()) : 0.0;

        return [$productCost, round($productCost + $productCost * $vatRate / 100, 4)];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()
            ->json($payload, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return list<string>
     */
    private function ingredients(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(fn (mixed $item): string => is_string($item) ? trim($item) : '', $value),
            fn (string $item): bool => $item !== '',
        )));
    }
}
