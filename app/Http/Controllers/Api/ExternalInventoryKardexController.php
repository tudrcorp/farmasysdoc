<?php

namespace App\Http\Controllers\Api;

use App\Enums\InventoryMovementType;
use App\Http\Controllers\Controller;
use App\Models\ExternalBranchDispatch;
use App\Models\Inventory;
use App\Models\InventoryAuditLine;
use App\Models\InventoryMovement;
use App\Models\OrderAcceptance;
use App\Models\ProductTransfer;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Support\Inventory\ApiClientBranches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Kardex de un producto en una sucursal visible, para la «Bitácora» de Inventario TDG en IntegraCorp.
 *
 * Solo lectura. Exige el permiso «kardex-inventario-tdg» del cliente API y que la sucursal del
 * inventario sea visible para ese cliente. Devuelve los movimientos del más reciente al más antiguo,
 * cada uno con el saldo que dejó (se reconstruye hacia atrás desde la existencia actual) y la
 * referencia legible de su documento (venta, compra, traslado, despacho a aliado, toma física…).
 *
 * También informa si el kardex cuadra: la suma de todos los movimientos contra la existencia.
 */
class ExternalInventoryKardexController extends Controller
{
    /** Movimientos por respuesta: los más recientes. El cuadre usa siempre todos. */
    public const MAX_MOVEMENTS = 500;

    public const DEFAULT_MOVEMENTS = 200;

    public function __invoke(Request $request, int $inventory): JsonResponse
    {
        $client = ApiClientBranches::client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $row = Inventory::query()->with(['product:id,name,barcode', 'branch:id,name'])->find($inventory);

        if ($row === null) {
            return $this->json(['message' => 'Ese producto no está en el inventario de Farmadoc.'], 404);
        }

        if (! $client->canSeeBranch((int) $row->branch_id)) {
            return $this->json(['message' => 'Esta clave del API no tiene acceso a la sucursal de ese producto.'], 403);
        }

        $limit = max(1, min(self::MAX_MOVEMENTS, (int) $request->query('limit', (string) self::DEFAULT_MOVEMENTS)));

        // product_id primero: usa el índice (product_id, created_at); inventory_id acota a esta sucursal.
        $movements = InventoryMovement::query()
            ->where('product_id', $row->product_id)
            ->where('inventory_id', $row->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $totals = InventoryMovement::query()
            ->where('product_id', $row->product_id)
            ->where('inventory_id', $row->getKey())
            ->selectRaw('COUNT(*) as movements, COALESCE(SUM(quantity), 0) as total, MIN(created_at) as first_at')
            ->first();

        $quantity = round((float) $row->quantity, 3);
        $movementsTotal = round((float) ($totals->total ?? 0), 3);
        $references = $this->references($movements);

        // Saldo después de cada movimiento: de la existencia actual hacia atrás.
        $balance = $quantity;
        $out = [];

        foreach ($movements as $movement) {
            $rawType = $movement->movement_type;
            $type = $rawType instanceof InventoryMovementType ? $rawType : InventoryMovementType::tryFrom((string) $rawType);
            $typeValue = $type?->value ?? (string) $rawType;
            $delta = round((float) $movement->quantity, 3);

            $out[] = [
                'id' => (int) $movement->getKey(),
                'type' => $typeValue,
                'type_label' => $type?->label() ?? ucfirst($typeValue),
                'quantity' => $delta,
                'balance_after' => round($balance, 3),
                'unit_cost' => $movement->unit_cost !== null ? round((float) $movement->unit_cost, 4) : null,
                'batch_number' => $movement->batch_number,
                'expiry_date' => $this->date($movement->expiry_date),
                'reference' => $references[(string) $movement->reference_type][(int) $movement->reference_id] ?? null,
                'reference_kind' => $this->referenceKind((string) $movement->reference_type),
                'notes' => $movement->notes !== null ? mb_substr((string) $movement->notes, 0, 1000) : null,
                'created_by' => $movement->created_by !== null ? mb_substr((string) $movement->created_by, 0, 255) : null,
                'created_at' => $movement->created_at?->toIso8601String(),
            ];

            $balance -= $delta;
        }

        return $this->json(['data' => [
            'inventory_id' => (int) $row->getKey(),
            'product_id' => (int) $row->product_id,
            'product_name' => $row->product?->name,
            'code' => filled($row->product?->barcode) ? (string) $row->product->barcode : '000'.$row->product_id,
            'branch_id' => (int) $row->branch_id,
            'branch_name' => $row->branch?->name,
            'quantity' => $quantity,
            'reserved_quantity' => round((float) $row->reserved_quantity, 3),
            'movements_count' => (int) ($totals->movements ?? 0),
            'movements_total' => $movementsTotal,
            'balanced' => abs($movementsTotal - $quantity) < 0.0005,
            'first_movement_at' => $totals?->first_at !== null ? Carbon::parse($totals->first_at)->toIso8601String() : null,
            'truncated' => (int) ($totals->movements ?? 0) > count($out),
            'generated_at' => now()->toIso8601String(),
            'movements' => $out,
        ]]);
    }

    /**
     * Referencia legible de cada documento, en una consulta por tipo (sin N+1).
     *
     * @param  Collection<int, InventoryMovement>  $movements
     * @return array<string, array<int, string>>
     */
    private function references(Collection $movements): array
    {
        $byType = [];

        foreach ($movements as $movement) {
            if ($movement->reference_type !== null && $movement->reference_id !== null) {
                $byType[(string) $movement->reference_type][(int) $movement->reference_id] = true;
            }
        }

        $out = [];

        foreach ($byType as $type => $ids) {
            $ids = array_keys($ids);

            try {
                $out[$type] = match ($type) {
                    Sale::class => Sale::query()->whereKey($ids)->pluck('sale_number', 'id')->all(),
                    ExternalBranchDispatch::class => ExternalBranchDispatch::query()->whereKey($ids)->pluck('reference', 'id')->all(),
                    ProductTransfer::class => ProductTransfer::query()->whereKey($ids)->get(['id', 'code', 'external_reference'])
                        ->mapWithKeys(fn (ProductTransfer $transfer): array => [(int) $transfer->getKey() => trim($transfer->code.($transfer->external_reference ? ' · '.$transfer->external_reference : ''))])
                        ->all(),
                    PurchaseItem::class => PurchaseItem::query()->whereKey($ids)->with('purchase:id,purchase_number')->get(['id', 'purchase_id'])
                        ->mapWithKeys(fn (PurchaseItem $item): array => [(int) $item->getKey() => (string) ($item->purchase?->purchase_number ?? 'Compra')])
                        ->all(),
                    InventoryAuditLine::class => InventoryAuditLine::query()->whereKey($ids)->pluck('inventory_audit_id', 'id')
                        ->map(fn (mixed $auditId): string => 'Toma física #'.$auditId)
                        ->all(),
                    OrderAcceptance::class => OrderAcceptance::query()->whereKey($ids)->pluck('delivery_note_number', 'id')
                        ->map(fn (mixed $note): string => filled($note) ? 'Nota de entrega '.$note : 'Nota de entrega')
                        ->all(),
                    default => [],
                };
            } catch (Throwable $exception) {
                report($exception);
                $out[$type] = [];
            }
        }

        return $out;
    }

    private function referenceKind(string $type): ?string
    {
        return match ($type) {
            Sale::class => 'venta',
            ExternalBranchDispatch::class => 'despacho-integracorp',
            ProductTransfer::class => 'traslado',
            PurchaseItem::class => 'compra',
            InventoryAuditLine::class => 'toma-fisica',
            OrderAcceptance::class => 'nota-de-entrega',
            default => null,
        };
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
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
