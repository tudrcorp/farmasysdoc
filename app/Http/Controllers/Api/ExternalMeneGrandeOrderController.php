<?php

namespace App\Http\Controllers\Api;

use App\Enums\ProductTransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AppendMeneGrandeOrderItemsRequest;
use App\Http\Requests\ReviewMeneGrandeTransferRequest;
use App\Http\Requests\StoreMeneGrandeOrderRequest;
use App\Models\ApiClient;
use App\Models\Order;
use App\Models\ProductTransfer;
use App\Services\Orders\MeneGrandeOrderAppender;
use App\Services\Orders\MeneGrandeOrderApproval;
use App\Services\Orders\MeneGrandeOrderPlacer;
use App\Support\Inventory\ApiClientBranches;
use App\Support\Orders\MeneGrandeManualItems;
use App\Support\Orders\MeneGrandeOrderFlow;
use App\Support\Orders\MeneGrandeTransferDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Pedido de Medicamentos de IntegraCorp (reposición por traslado desde Las Delicias): crear, consultar,
 * aprobar el traslado o reportar una diferencia. Exige el permiso «pedidos-mene-grande» en el cliente
 * API y solo opera sobre sucursales visibles para la clave ({@see ApiClientBranches}): si el
 * administrador le quita una sucursal, la clave deja de ver y de aprobar los pedidos de esa sucursal.
 */
class ExternalMeneGrandeOrderController extends Controller
{
    public function store(StoreMeneGrandeOrderRequest $request, MeneGrandeOrderPlacer $placer): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $resolved = ApiClientBranches::resolve($client, $request->validated('branch_id'), forOrders: true);

        if ($resolved['branch'] === null) {
            return $this->json(['message' => $resolved['message']], $resolved['status']);
        }

        try {
            $result = $placer->place($request->validated(), $this->actor($request), $resolved['branch']);
        } catch (HttpException $exception) {
            return $this->json(['message' => $exception->getMessage()], $exception->getStatusCode());
        }

        return $this->json([
            'message' => $result['duplicate'] ? 'El pedido ya estaba registrado.' : 'Pedido creado correctamente.',
            'duplicate' => $result['duplicate'],
            'data' => $this->payload($result['order']),
        ], $result['duplicate'] ? 200 : 201);
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $record = $this->find($request, $order);

        return $record instanceof JsonResponse ? $record : $this->json(['data' => $this->payload($record)]);
    }

    /**
     * Agrega productos a un pedido pendiente (Fallas de inventario de IntegraCorp). Idempotente por
     * referencia; se rechaza si Farmadoc ya creó el traslado.
     */
    public function append(AppendMeneGrandeOrderItemsRequest $request, string $order, MeneGrandeOrderAppender $appender): JsonResponse
    {
        $record = $this->find($request, $order);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        try {
            $result = $appender->append($record, $request->validated(), $this->actor($request));
        } catch (HttpException $exception) {
            return $this->json(['message' => $exception->getMessage(), 'data' => $this->payload($record->fresh() ?? $record)], $exception->getStatusCode());
        }

        return $this->json([
            'message' => $result['duplicate'] ? 'Esos productos ya se habían agregado.' : 'Productos agregados al pedido.',
            'duplicate' => $result['duplicate'],
            'data' => $this->payload($result['order']),
        ]);
    }

    public function approve(ReviewMeneGrandeTransferRequest $request, string $order, MeneGrandeOrderApproval $approval): JsonResponse
    {
        $record = $this->find($request, $order);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        try {
            $result = $approval->approve($record, (string) $request->validated('fingerprint'), (string) $request->validated('reviewed_by'), $this->actor($request));
        } catch (HttpException $exception) {
            return $this->json(['message' => $exception->getMessage(), 'data' => $this->payload($record->fresh() ?? $record)], $exception->getStatusCode());
        }

        return $this->json([
            'message' => $result['already'] ? 'El traslado ya estaba aprobado.' : 'Traslado aprobado: el inventario ya está en '.($record->delivery_recipient_name ?: 'la sucursal destino').'.',
            'already' => $result['already'],
            'data' => $this->payload($record->fresh() ?? $record),
        ]);
    }

    public function difference(ReviewMeneGrandeTransferRequest $request, string $order, MeneGrandeOrderApproval $approval): JsonResponse
    {
        $record = $this->find($request, $order);

        if ($record instanceof JsonResponse) {
            return $record;
        }

        try {
            $approval->reportDifference($record, (string) $request->validated('fingerprint'), (string) $request->validated('note'), (string) $request->validated('reviewed_by'));
        } catch (HttpException $exception) {
            return $this->json(['message' => $exception->getMessage(), 'data' => $this->payload($record->fresh() ?? $record)], $exception->getStatusCode());
        }

        return $this->json([
            'message' => 'Diferencia reportada a Farmadoc.',
            'data' => $this->payload($record->fresh() ?? $record),
        ]);
    }

    /**
     * Pedido de reposición de una sucursal que la clave puede ver; si no, la respuesta de error.
     */
    private function find(Request $request, string $orderNumber): Order|JsonResponse
    {
        $order = Order::query()
            ->where('order_number', $orderNumber)
            ->where('fulfillment_channel', MeneGrandeOrderFlow::CHANNEL)
            ->first();

        if ($order === null) {
            return $this->json(['message' => 'No se encontró ese pedido de medicamentos.'], 404);
        }

        $client = ApiClientBranches::client($request);

        if ($client === null || ! $client->canSeeBranch((int) $order->branch_id)) {
            return $this->json(['message' => 'Esta clave del API ya no tiene acceso a la sucursal de este pedido. Pida al administrador de Farmadoc que la marque en la clave.'], 403);
        }

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Order $order): array
    {
        $order->load(['items.product', 'serviceOrder', 'productTransfers']);
        $transfer = MeneGrandeOrderFlow::currentTransfer($order);

        if ($transfer instanceof ProductTransfer) {
            MeneGrandeTransferDocuments::ensure($transfer);
        }

        $fingerprint = $transfer instanceof ProductTransfer ? MeneGrandeOrderFlow::fingerprint($transfer) : null;
        $flow = MeneGrandeOrderFlow::orderFlowStatus($order, $transfer, $fingerprint);

        $lines = $transfer instanceof ProductTransfer && $transfer->status !== ProductTransferStatus::Cancelled
            ? MeneGrandeOrderFlow::comparison($order, $transfer)
            : array_map(fn (array $row): array => [...$row, 'transferred' => null, 'status' => 'pendiente'], MeneGrandeOrderFlow::comparison($order, null));

        return [
            'order_id' => $order->getKey(),
            'order_number' => $order->order_number,
            'service_order_number' => $order->serviceOrder?->service_order_number,
            'destination' => $order->delivery_recipient_name,
            'destination_branch_id' => $order->branch_id !== null ? (int) $order->branch_id : null,
            'status' => $flow,
            'order_status' => $order->status?->value,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
            'transfer' => $transfer instanceof ProductTransfer ? [
                'code' => $transfer->code,
                'status' => $transfer->status?->value,
                'status_label' => $transfer->status?->label(),
                'fingerprint' => $fingerprint,
                'created_at' => $transfer->created_at?->toIso8601String(),
                'in_progress_at' => $transfer->in_progress_at?->toIso8601String(),
                'completed_at' => $transfer->completed_at?->toIso8601String(),
                'difference' => $transfer->partner_review_status === MeneGrandeOrderFlow::REVIEW_DIFFERENCE ? [
                    'note' => $transfer->partner_review_note,
                    'reported_at' => $transfer->partner_reviewed_at?->toIso8601String(),
                    'reported_by' => $transfer->partner_reviewed_by,
                    'current' => $fingerprint !== null && MeneGrandeOrderFlow::differenceIsCurrent($transfer, $fingerprint),
                ] : null,
                'approved_at' => $transfer->partner_approved_at?->toIso8601String(),
                'approved_by' => $transfer->partner_approved_by,
            ] : null,
            'lines' => $lines,
            'manual_lines' => MeneGrandeManualItems::clean($order->manual_items),
            'manual_resolution' => $order->manual_resolved_at !== null ? [
                'resolved_at' => $order->manual_resolved_at->toIso8601String(),
                'resolved_by' => $order->manual_resolved_by,
                'note' => $order->manual_resolution_note,
            ] : null,
            'documents' => $transfer instanceof ProductTransfer ? MeneGrandeTransferDocuments::forApi($transfer) : [],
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
