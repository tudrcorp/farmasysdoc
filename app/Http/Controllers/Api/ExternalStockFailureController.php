<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExternalStockFailureRequest;
use App\Models\InventoryStockFailure;
use App\Services\Inventory\ExternalStockFailureRegistrar;
use App\Support\Inventory\ApiClientBranches;
use Illuminate\Http\JsonResponse;

/**
 * Fallas de existencia de telemedicina: IntegraCorp informa cada falla (al recetar o al entregar) de
 * una sucursal visible y Farmadoc la registra en «Fallas de existencia». También recibe la revisión.
 * Exige el permiso «despachos-telemedicina» (despachos y fallas de telemedicina).
 */
class ExternalStockFailureController extends Controller
{
    public function store(StoreExternalStockFailureRequest $request, ExternalStockFailureRegistrar $registrar): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $branch = ApiClientBranches::resolve($client, $request->validated('branch_id'), forOrders: false);

        if ($branch['branch'] === null) {
            return $this->json(['message' => 'Sucursal: '.$branch['message']], $branch['status']);
        }

        $result = $registrar->register($request->validated(), $branch['branch'], $client);

        return $this->json([
            'message' => $result['created'] ? 'Falla registrada.' : 'La falla ya estaba registrada; se actualizó su revisión.',
            'created' => $result['created'],
            'data' => $this->payload($result['failure']),
        ], $result['created'] ? 201 : 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(InventoryStockFailure $failure): array
    {
        return [
            'id' => (int) $failure->getKey(),
            'reference' => $failure->external_reference,
            'branch_id' => (int) $failure->branch_id,
            'product_id' => $failure->product_id !== null ? (int) $failure->product_id : null,
            'review_status' => $failure->review_status,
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
