<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExternalInventoryAdjustmentRequest;
use App\Models\ApiClient;
use App\Models\ExternalInventoryAdjustment;
use App\Services\Inventory\ExternalInventoryAdjuster;
use App\Support\Inventory\ApiClientBranches;
use App\Support\Inventory\InventoryAdjustmentReason;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Ajustes de inventario desde IntegraCorp (Ajustes de Inventario): aumentar o disminuir existencias de
 * una sucursal visible con un motivo del catálogo de Farmadoc y una explicación. Exige el permiso
 * «ajustes-inventario-tdg» en el cliente API. Se aplican al instante ({@see ExternalInventoryAdjuster}).
 */
class ExternalInventoryAdjustmentController extends Controller
{
    public function store(StoreExternalInventoryAdjustmentRequest $request, ExternalInventoryAdjuster $adjuster): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $branch = ApiClientBranches::resolve($client, $request->validated('branch_id'), forOrders: false);

        if ($branch['branch'] === null) {
            return $this->json(['message' => 'Sucursal: '.$branch['message']], $branch['status']);
        }

        try {
            $result = $adjuster->adjust($request->validated(), $branch['branch'], $client, 'api:'.$client->name);
        } catch (HttpException $exception) {
            return $this->json(['message' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => $result['duplicate'] ? 'El ajuste ya estaba aplicado.' : 'Ajuste aplicado.',
            'duplicate' => $result['duplicate'],
            'data' => $this->payload($result['adjustment']),
        ], $result['duplicate'] ? 200 : 201);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $client = ApiClientBranches::client($request);
        $adjustment = ExternalInventoryAdjustment::query()->where('reference', $reference)->first();

        if ($adjustment === null) {
            return $this->json(['message' => 'No se encontró ese ajuste en Farmadoc.'], 404);
        }

        if ($client === null || ! $client->canSeeBranch((int) $adjustment->branch_id)) {
            return $this->json(['message' => 'Esta clave del API ya no tiene acceso a la sucursal de este ajuste.'], 403);
        }

        return $this->json(['data' => $this->payload($adjustment)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ExternalInventoryAdjustment $adjustment): array
    {
        $adjustment->loadMissing('branch:id,name');

        return [
            'reference' => $adjustment->reference,
            'branch_id' => (int) $adjustment->branch_id,
            'branch_name' => $adjustment->branch?->name,
            'reason' => $adjustment->reason,
            'reason_label' => InventoryAdjustmentReason::label($adjustment->reason),
            'requested_by' => $adjustment->requested_by,
            'applied_at' => $adjustment->created_at?->toIso8601String(),
            'lines' => array_values(array_map(fn (array $line): array => [
                'product_id' => (int) ($line['product_id'] ?? 0),
                'name' => $line['product_name'] ?? null,
                'quantity_delta' => (float) ($line['quantity_delta'] ?? 0),
                'quantity_before' => (float) ($line['quantity_before'] ?? 0),
                'quantity_after' => (float) ($line['quantity_after'] ?? 0),
            ], (array) $adjustment->lines)),
        ];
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
