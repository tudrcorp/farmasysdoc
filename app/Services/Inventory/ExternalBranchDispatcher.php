<?php

namespace App\Services\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\ApiClient;
use App\Models\Branch;
use App\Models\ExternalBranchDispatch;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Descuenta de una sucursal lo que IntegraCorp entregó a un paciente de telemedicina.
 *
 * Reglas (acordadas con IntegraCorp):
 * - La entrega ya ocurrió: nunca se rechaza por existencia. Se descuenta lo disponible y se informa
 *   lo que faltó por línea; IntegraCorp lo registra como falla de inventario.
 * - Con «permitir saldo negativo» en la sucursal se descuenta todo lo entregado.
 * - Idempotente por referencia: repetir la petición devuelve el resultado guardado sin volver a descontar.
 * - Todo en una transacción con las filas de inventario bloqueadas; los movimientos usan el mismo
 *   despacho por lotes (FEFO) que las notas de entrega a aliados.
 */
final class ExternalBranchDispatcher
{
    public function __construct(private readonly FefoLotSaleDispatchService $fefo) {}

    /**
     * @param  array{reference: string, requested_by: string, context?: array<string, mixed>|null, lines: list<array{inventory_id: int, product_id?: int|null, quantity: int, line_reference?: string|null}>}  $data
     * @return array{dispatch: ExternalBranchDispatch, duplicate: bool}
     */
    public function dispatch(array $data, Branch $branch, ?ApiClient $client, string $actor): array
    {
        $existing = ExternalBranchDispatch::query()->where('reference', $data['reference'])->first();

        if ($existing instanceof ExternalBranchDispatch) {
            return ['dispatch' => $existing, 'duplicate' => true];
        }

        try {
            $dispatch = DB::transaction(fn (): ExternalBranchDispatch => $this->apply($data, $branch, $client, $actor));
        } catch (QueryException $exception) {
            // Dos peticiones simultáneas con la misma referencia: gana la primera.
            $existing = ExternalBranchDispatch::query()->where('reference', $data['reference'])->first();

            if ($existing instanceof ExternalBranchDispatch) {
                return ['dispatch' => $existing, 'duplicate' => true];
            }

            throw $exception;
        }

        return ['dispatch' => $dispatch, 'duplicate' => false];
    }

    /**
     * @param  array{reference: string, requested_by: string, context?: array<string, mixed>|null, lines: list<array{inventory_id: int, product_id?: int|null, quantity: int, line_reference?: string|null}>}  $data
     */
    private function apply(array $data, Branch $branch, ?ApiClient $client, string $actor): ExternalBranchDispatch
    {
        $dispatch = ExternalBranchDispatch::query()->create([
            'reference' => $data['reference'],
            'api_client_id' => $client?->getKey(),
            'branch_id' => $branch->getKey(),
            'context' => $data['context'] ?? null,
            'lines' => [],
            'requested_by' => $data['requested_by'],
            'created_by' => $actor,
        ]);

        $label = self::movementLabel($data);
        $results = [];
        $requestedTotal = 0.0;
        $dispatchedTotal = 0.0;

        // Bloqueo en orden estable para no provocar interbloqueos con otras salidas.
        $lines = $data['lines'];
        usort($lines, fn (array $left, array $right): int => (int) $left['inventory_id'] <=> (int) $right['inventory_id']);

        foreach ($lines as $line) {
            $requested = (float) $line['quantity'];
            $requestedTotal += $requested;

            $inventory = Inventory::query()
                ->whereKey((int) $line['inventory_id'])
                ->where('branch_id', $branch->getKey())
                ->lockForUpdate()
                ->first();

            $product = $inventory instanceof Inventory ? Product::query()->find($inventory->product_id) : null;

            if (! $inventory instanceof Inventory || ! $product instanceof Product
                || (filled($line['product_id'] ?? null) && (int) $line['product_id'] !== (int) $inventory->product_id)) {
                $results[] = $this->result($line, null, $requested, 0.0, null, ExternalBranchDispatch::LINE_NOT_FOUND);

                continue;
            }

            $availableBefore = round(max(0.0, (float) $inventory->quantity - (float) $inventory->reserved_quantity), 3);
            $dispatched = $inventory->allow_negative_stock ? $requested : min($requested, $availableBefore);

            if ($dispatched > 0.0001) {
                $inventory->quantity = round((float) $inventory->quantity - $dispatched, 3);
                $inventory->last_movement_at = now();
                $inventory->updated_by = $actor;
                $inventory->save();

                $this->fefo->dispatchLine(
                    (int) $branch->getKey(),
                    $product,
                    $dispatched,
                    $inventory,
                    $dispatch,
                    $label,
                    $actor,
                    InventoryMovementType::PartnerDispatch,
                );
            }

            $dispatchedTotal += $dispatched;
            $status = match (true) {
                $dispatched >= $requested - 0.0001 => ExternalBranchDispatch::LINE_DISPATCHED,
                $dispatched > 0.0001 => ExternalBranchDispatch::LINE_PARTIAL,
                default => ExternalBranchDispatch::LINE_OUT_OF_STOCK,
            };

            $results[] = $this->result($line, (string) $product->name, $requested, $dispatched, $availableBefore, $status, (int) $product->getKey());
        }

        $dispatch->forceFill([
            'lines' => $results,
            'requested_total' => round($requestedTotal, 3),
            'dispatched_total' => round($dispatchedTotal, 3),
        ])->save();

        return $dispatch;
    }

    /**
     * @param  array{inventory_id: int, product_id?: int|null, quantity: int, line_reference?: string|null}  $line
     * @return array{inventory_id: int, product_id: int|null, name: string|null, requested: float, dispatched: float, shortfall: float, available_before: float|null, status: string, line_reference: string|null}
     */
    private function result(array $line, ?string $name, float $requested, float $dispatched, ?float $availableBefore, string $status, ?int $productId = null): array
    {
        return [
            'inventory_id' => (int) $line['inventory_id'],
            'product_id' => $productId ?? (filled($line['product_id'] ?? null) ? (int) $line['product_id'] : null),
            'name' => $name,
            'requested' => round($requested, 3),
            'dispatched' => round($dispatched, 3),
            'shortfall' => round(max(0.0, $requested - $dispatched), 3),
            'available_before' => $availableBefore,
            'status' => $status,
            'line_reference' => filled($line['line_reference'] ?? null) ? (string) $line['line_reference'] : null,
        ];
    }

    /**
     * Nota del movimiento: orden de servicio y cotización de IntegraCorp para ubicar la entrega en ambos
     * sistemas. «Telemedicina · Orden ORD-1155 · Cotización COT-000489 · Caso … · Paciente … · IC-OS1155-B72 · Analista».
     *
     * @param  array{reference: string, requested_by: string, context?: array<string, mixed>|null}  $data
     */
    public static function movementLabel(array $data): string
    {
        $context = is_array($data['context'] ?? null) ? $data['context'] : [];
        $text = static fn (mixed $value): string => trim((string) $value);
        $parts = ['Telemedicina'];

        $parts[] = 'Orden '.($text($context['service_order'] ?? '') !== '' ? $text($context['service_order']) : 'sin orden');
        $parts[] = 'Cotización '.($text($context['quote_number'] ?? '') !== '' ? $text($context['quote_number']) : 'sin cotización');

        if ($text($context['case_code'] ?? '') !== '') {
            $parts[] = 'Caso '.$text($context['case_code']);
        }

        if ($text($context['patient_name'] ?? '') !== '') {
            $parts[] = 'Paciente '.$text($context['patient_name']).($text($context['patient_identification'] ?? '') !== '' ? ' ('.$text($context['patient_identification']).')' : '');
        }

        $parts[] = $data['reference'];
        $parts[] = $data['requested_by'];

        return implode(' · ', $parts);
    }
}
