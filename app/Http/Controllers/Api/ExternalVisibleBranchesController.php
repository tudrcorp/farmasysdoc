<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApiClientAbility;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Support\Inventory\ApiClientBranches;
use App\Support\Inventory\LasDeliciasBranch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sucursales que esta clave del API puede ver (las marca el administrador en la clave), con lo que
 * puede hacer en cada una: ver su inventario (Inventario TDG), pedirle reposición (Pedido de Medicamentos)
 * trasladar entre ellas (traslados entre sucursales TDG) y ajustar su inventario (Ajustes de Inventario).
 */
class ExternalVisibleBranchesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $origin = LasDeliciasBranch::resolve();
        $inventory = $client->hasAbility(ApiClientAbility::MeneGrandeInventory);
        $orders = $client->hasAbility(ApiClientAbility::MeneGrandeOrders);
        $transfers = $client->hasAbility(ApiClientAbility::BranchTransfers);
        $adjustments = $client->hasAbility(ApiClientAbility::InventoryAdjustments);

        $data = ApiClientBranches::visible($client)
            ->map(fn (Branch $branch): array => [
                'id' => (int) $branch->getKey(),
                'code' => $branch->code,
                'name' => $branch->name,
                'city' => $branch->city,
                'state' => $branch->state,
                'inventory' => $inventory,
                'orders' => $orders && ($origin === null || (int) $origin->getKey() !== (int) $branch->getKey()),
                'transfers' => $transfers,
                'adjustments' => $adjustments,
            ])
            ->values()
            ->all();

        return $this->json([
            'origin' => $origin instanceof Branch ? ['id' => (int) $origin->getKey(), 'name' => $origin->name] : null,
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
