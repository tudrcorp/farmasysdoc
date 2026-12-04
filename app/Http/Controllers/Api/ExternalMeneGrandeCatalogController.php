<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Support\Inventory\ApiClientBranches;
use App\Support\Orders\MeneGrandeOrderFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Catálogo de Pedido de Medicamentos: productos activos de Las Delicias con lo disponible en Las Delicias
 * y lo que hay hoy en la sucursal destino (`?branch_id=`, una de las visibles para la clave; ver
 * {@see ApiClientBranches}). Sin costos ni precios.
 */
class ExternalMeneGrandeCatalogController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $resolved = ApiClientBranches::resolve($client, $request->query('branch_id'), forOrders: true);
        $destination = $resolved['branch'];

        if ($destination === null) {
            return $this->json(['message' => $resolved['message']], $resolved['status']);
        }

        $origin = MeneGrandeOrderFlow::origin();

        if ($origin === null) {
            return $this->json(['message' => 'No se encontró la sucursal Las Delicias activa.'], 404);
        }

        $destinationStock = Inventory::query()
            ->where('branch_id', $destination->getKey())
            ->pluck('quantity', 'product_id')
            ->map(fn ($quantity): float => round((float) $quantity, 3))
            ->all();

        $data = [];

        Inventory::query()
            ->select(['id', 'product_id', 'product_category_id', 'quantity', 'reserved_quantity', 'active_ingredient', 'concentration', 'presentation_type'])
            ->where('branch_id', $origin->getKey())
            ->whereHas('product', fn ($query) => $query->where('is_active', true))
            ->with(['product:id,name,sku,barcode,requires_prescription,is_controlled_substance', 'productCategory:id,name'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$data, $destinationStock): void {
                foreach ($rows as $inventory) {
                    $product = $inventory->product;

                    if ($product === null) {
                        continue;
                    }

                    $ingredients = is_array($inventory->active_ingredient)
                        ? array_values(array_filter($inventory->active_ingredient, fn (mixed $value): bool => is_string($value) && trim($value) !== ''))
                        : [];

                    $data[] = [
                        'product_id' => (int) $product->id,
                        'name' => $product->name,
                        'code' => filled($product->barcode) ? (string) $product->barcode : '000'.$product->id,
                        'sku' => $product->sku,
                        'category' => $inventory->productCategory?->name,
                        'concentration' => $inventory->concentration,
                        'presentation_type' => $inventory->presentation_type,
                        'active_ingredients' => $ingredients,
                        'requires_prescription' => (bool) $product->requires_prescription,
                        'is_controlled_substance' => (bool) $product->is_controlled_substance,
                        'origin_available' => max(0.0, round((float) $inventory->quantity - (float) $inventory->reserved_quantity, 3)),
                        'destination_quantity' => $destinationStock[(int) $product->id] ?? 0.0,
                    ];
                }
            });

        return $this->json([
            'origin' => ['id' => $origin->getKey(), 'name' => $origin->name],
            'destination' => ['id' => $destination->getKey(), 'name' => $destination->name],
            'generated_at' => now()->toIso8601String(),
            'count' => count($data),
            'data' => $data,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'no-store, private');
    }
}
