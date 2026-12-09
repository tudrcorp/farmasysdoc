<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExternalBranchDispatchRequest;
use App\Models\ApiClient;
use App\Models\ExternalBranchDispatch;
use App\Services\Inventory\ExternalBranchDispatcher;
use App\Support\Inventory\ApiClientBranches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Despachos de telemedicina: IntegraCorp informa lo que entregó a un paciente desde una sucursal
 * visible y Farmadoc lo descuenta ({@see ExternalBranchDispatcher}). Exige el permiso
 * «despachos-telemedicina» en el cliente API. Nunca rechaza por existencia: informa lo que faltó.
 */
class ExternalBranchDispatchController extends Controller
{
    public function store(StoreExternalBranchDispatchRequest $request, ExternalBranchDispatcher $dispatcher): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $branch = ApiClientBranches::resolve($client, $request->validated('branch_id'), forOrders: false);

        if ($branch['branch'] === null) {
            return $this->json(['message' => 'Sucursal: '.$branch['message']], $branch['status']);
        }

        $result = $dispatcher->dispatch($request->validated(), $branch['branch'], $client, $this->actor($client));

        return $this->json([
            'message' => $result['duplicate'] ? 'El despacho ya estaba registrado.' : 'Despacho registrado.',
            'duplicate' => $result['duplicate'],
            'data' => $this->payload($result['dispatch']),
        ], $result['duplicate'] ? 200 : 201);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $client = ApiClientBranches::client($request);
        $dispatch = ExternalBranchDispatch::query()->where('reference', $reference)->first();

        if ($dispatch === null) {
            return $this->json(['message' => 'No se encontró ese despacho en Farmadoc.'], 404);
        }

        if ($client === null || ! $client->canSeeBranch((int) $dispatch->branch_id)) {
            return $this->json(['message' => 'Esta clave del API ya no tiene acceso a la sucursal de este despacho.'], 403);
        }

        return $this->json(['data' => $this->payload($dispatch)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ExternalBranchDispatch $dispatch): array
    {
        $dispatch->loadMissing('branch:id,name');

        return [
            'reference' => $dispatch->reference,
            'branch_id' => (int) $dispatch->branch_id,
            'branch_name' => $dispatch->branch?->name,
            'requested_total' => (float) $dispatch->requested_total,
            'dispatched_total' => (float) $dispatch->dispatched_total,
            'requested_by' => $dispatch->requested_by,
            'created_at' => $dispatch->created_at?->toIso8601String(),
            'lines' => array_values((array) $dispatch->lines),
        ];
    }

    private function actor(ApiClient $client): string
    {
        return 'api:'.$client->name;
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
