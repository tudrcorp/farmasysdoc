<?php

namespace App\Http\Controllers\Api;

use App\Enums\ProductTransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExternalBranchTransferRequest;
use App\Models\ApiClient;
use App\Models\ProductTransfer;
use App\Models\ProductTransferItem;
use App\Services\Inventory\ExternalBranchTransferPlacer;
use App\Support\Inventory\ApiClientBranches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Traslados entre sucursales TDG solicitados desde IntegraCorp: crear y consultar su estado. Exige el
 * permiso «traslados-sucursales-tdg» en el cliente API; origen y destino deben ser sucursales visibles
 * para la clave ({@see ApiClientBranches}). La aprobación es de Farmadoc (flujo normal de traslados).
 */
class ExternalBranchTransferController extends Controller
{
    public function store(StoreExternalBranchTransferRequest $request, ExternalBranchTransferPlacer $placer): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $origin = ApiClientBranches::resolve($client, $request->validated('from_branch_id'), forOrders: false);

        if ($origin['branch'] === null) {
            return $this->json(['message' => 'Sucursal de origen: '.$origin['message']], $origin['status']);
        }

        $destination = ApiClientBranches::resolve($client, $request->validated('to_branch_id'), forOrders: false);

        if ($destination['branch'] === null) {
            return $this->json(['message' => 'Sucursal destino: '.$destination['message']], $destination['status']);
        }

        try {
            $result = $placer->place($request->validated(), $origin['branch'], $destination['branch'], $this->actor($request));
        } catch (HttpException $exception) {
            return $this->json(['message' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => $result['duplicate'] ? 'El traslado ya estaba registrado.' : 'Traslado registrado. Queda pendiente de aprobación en Farmadoc.',
            'duplicate' => $result['duplicate'],
            'data' => $this->payload($result['transfer']),
        ], $result['duplicate'] ? 200 : 201);
    }

    public function show(Request $request, string $transfer): JsonResponse
    {
        $client = ApiClientBranches::client($request);
        $record = ProductTransfer::query()
            ->where('external_reference', $transfer)
            ->whereNull('order_id')
            ->first();

        if ($record === null) {
            return $this->json(['message' => 'No se encontró ese traslado en Farmadoc.'], 404);
        }

        if ($client === null || (! $client->canSeeBranch((int) $record->from_branch_id) && ! $client->canSeeBranch((int) $record->to_branch_id))) {
            return $this->json(['message' => 'Esta clave del API ya no tiene acceso a las sucursales de este traslado.'], 403);
        }

        return $this->json(['data' => $this->payload($record)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ProductTransfer $transfer): array
    {
        $transfer->loadMissing(['items.product:id,name,sku,barcode', 'fromBranch:id,name', 'toBranch:id,name']);
        $status = $transfer->status instanceof ProductTransferStatus ? $transfer->status : ProductTransferStatus::tryFrom((string) $transfer->status);
        $cancelled = $status === ProductTransferStatus::Cancelled;

        return [
            'transfer_number' => $transfer->external_reference,
            'code' => $transfer->code,
            'status' => $status?->value,
            'status_label' => $status?->label(),
            'from_branch_id' => (int) $transfer->from_branch_id,
            'from_branch_name' => $transfer->fromBranch?->name,
            'to_branch_id' => (int) $transfer->to_branch_id,
            'to_branch_name' => $transfer->toBranch?->name,
            'requested_by' => $transfer->external_requested_by,
            'created_at' => $transfer->created_at?->toIso8601String(),
            'in_progress_at' => $transfer->in_progress_at?->toIso8601String(),
            'completed_at' => $transfer->completed_at?->toIso8601String(),
            'completed_by' => $transfer->completed_by,
            'cancelled_at' => $cancelled ? $transfer->updated_at?->toIso8601String() : null,
            'cancelled_by' => $cancelled ? $transfer->updated_by : null,
            'updated_at' => $transfer->updated_at?->toIso8601String(),
            'items' => $transfer->items
                ->sortBy('id')
                ->map(fn (ProductTransferItem $item): array => [
                    'product_id' => (int) $item->product_id,
                    'name' => $item->product?->name,
                    'code' => filled($item->product?->barcode) ? (string) $item->product->barcode : $item->product?->sku,
                    'quantity' => (float) $item->quantity,
                ])
                ->values()
                ->all(),
        ];
    }

    private function actor(Request $request): string
    {
        $client = $request->attributes->get('apiClient');

        return 'api:'.($client instanceof ApiClient ? $client->name : 'external');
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
