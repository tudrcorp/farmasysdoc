<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Support\Inventory\InventoryStockHealth;
use App\Support\Inventory\MeneGrandeBranch;
use Illuminate\Http\JsonResponse;

/**
 * Existencias de la sucursal «MENE GRANDE - MAPFRE TDG» para IntegraCorp. Solo cantidades: no expone
 * costos, precios, IVA ni datos de auditoría interna. Exige el permiso
 * {@see \App\Enums\ApiClientAbility::MeneGrandeInventory} en el cliente API.
 */
class ExternalMeneGrandeInventoryController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $branch = MeneGrandeBranch::resolve();

        if ($branch === null) {
            return $this->json(['message' => 'No hay una sucursal activa de MENE GRANDE.'], 404);
        }

        $data = [];

        Inventory::query()
            ->select([
                'id', 'branch_id', 'product_id', 'product_category_id', 'quantity', 'reserved_quantity',
                'reorder_point', 'minimum_stock', 'maximum_stock', 'storage_location', 'allow_negative_stock',
                'active_ingredient', 'concentration', 'presentation_type', 'last_movement_at',
                'last_stock_take_at', 'updated_at',
            ])
            ->where('branch_id', $branch->id)
            ->with([
                'product:id,name,barcode,is_active',
                'productCategory:id,name',
            ])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$data): void {
                foreach ($rows as $inventory) {
                    $data[] = $this->row($inventory);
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
            'count' => count($data),
            'data' => $data,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Inventory $inventory): array
    {
        $product = $inventory->product;
        $ingredients = is_array($inventory->active_ingredient)
            ? array_values(array_filter($inventory->active_ingredient, fn (mixed $value): bool => is_string($value) && trim($value) !== ''))
            : [];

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
        ];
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
}
