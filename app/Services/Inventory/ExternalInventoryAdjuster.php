<?php

namespace App\Services\Inventory;

use App\Models\ApiClient;
use App\Models\Branch;
use App\Models\ExternalInventoryAdjustment;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Aplica un ajuste de inventario que pide IntegraCorp sobre una sucursal visible para su clave.
 *
 * - Usa el servicio normal de ajustes ({@see InventoryAdjustmentApplyService}): mismo kardex, mismas
 *   reglas (sin saldo negativo salvo que el inventario lo permita) y queda en «Ajustes de inventario».
 * - Todo o nada: si un producto no se puede ajustar, no se ajusta ninguno (422 con el motivo).
 * - Costo: solo se usa el que envía IntegraCorp cuando el producto no tiene costo en Farmadoc; nunca
 *   cambia el costo de un producto que ya lo tiene.
 * - Idempotente por referencia: repetir la petición devuelve el resultado guardado sin volver a ajustar.
 */
final class ExternalInventoryAdjuster
{
    public function __construct(private readonly InventoryAdjustmentApplyService $adjustments) {}

    /**
     * @param  array{reference: string, reason: string, notes: string, requested_by: string, items: list<array{product_id: int, quantity: int, unit_cost?: float|int|string|null}>}  $data
     * @return array{adjustment: ExternalInventoryAdjustment, duplicate: bool}
     *
     * @throws HttpException 422 si el ajuste no se puede aplicar
     */
    public function adjust(array $data, Branch $branch, ?ApiClient $client, string $actor): array
    {
        $existing = ExternalInventoryAdjustment::query()->where('reference', $data['reference'])->first();

        if ($existing instanceof ExternalInventoryAdjustment) {
            return ['adjustment' => $existing, 'duplicate' => true];
        }

        $items = $this->items($data['items']);

        try {
            $adjustment = DB::transaction(function () use ($data, $branch, $client, $actor, $items): ExternalInventoryAdjustment {
                $adjustment = ExternalInventoryAdjustment::query()->create([
                    'reference' => $data['reference'],
                    'api_client_id' => $client?->getKey(),
                    'branch_id' => $branch->getKey(),
                    'reason' => $data['reason'],
                    'notes' => trim($data['notes']),
                    'lines' => [],
                    'requested_by' => $data['requested_by'],
                    'created_by' => $actor,
                ]);

                $lines = $this->adjustments->apply(
                    branchId: (int) $branch->getKey(),
                    reason: $data['reason'],
                    items: $items['rows'],
                    notes: 'IntegraCorp '.$data['reference'].': '.trim($data['notes']),
                    actor: null,
                    actorLabel: 'IntegraCorp · '.$data['requested_by'],
                );

                $adjustment->forceFill(['lines' => $lines])->save();

                return $adjustment;
            });
        } catch (ValidationException $exception) {
            throw new HttpException(422, $this->message($exception, $items['names']));
        } catch (QueryException $exception) {
            // Dos peticiones simultáneas con la misma referencia: gana la primera.
            $existing = ExternalInventoryAdjustment::query()->where('reference', $data['reference'])->first();

            if ($existing instanceof ExternalInventoryAdjustment) {
                return ['adjustment' => $existing, 'duplicate' => true];
            }

            throw $exception;
        }

        return ['adjustment' => $adjustment, 'duplicate' => false];
    }

    /**
     * Filas para el servicio de ajustes. El costo y la categoría solo van cuando el producto no tiene costo.
     *
     * @param  list<array{product_id: int, quantity: int, unit_cost?: float|int|string|null}>  $items
     * @return array{rows: list<array<string, mixed>>, names: list<string>}
     */
    private function items(array $items): array
    {
        $products = Product::query()
            ->whereKey(array_map(fn (array $item): int => (int) $item['product_id'], $items))
            ->get(['id', 'name', 'cost_price', 'product_category_id'])
            ->keyBy('id');

        $rows = [];
        $names = [];

        foreach ($items as $item) {
            $product = $products->get((int) $item['product_id']);

            if (! $product instanceof Product) {
                throw new HttpException(422, 'El producto '.(int) $item['product_id'].' no existe en Farmadoc.');
            }

            $name = (string) $product->name;
            $row = ['product_id' => (int) $product->getKey(), 'quantity' => (int) $item['quantity']];

            if ((float) ($product->cost_price ?? 0) <= 0.00001) {
                $unitCost = is_numeric($item['unit_cost'] ?? null) ? round((float) $item['unit_cost'], 2) : 0.0;

                if ($unitCost <= 0) {
                    throw new HttpException(422, $name.': no tiene costo en Farmadoc. Indique el costo unitario.');
                }

                if ($product->product_category_id === null) {
                    throw new HttpException(422, $name.': no tiene categoría en Farmadoc. Asígnela allá antes de ajustarlo.');
                }

                $row['unit_cost_snapshot'] = $unitCost;
                $row['product_category_id'] = (int) $product->product_category_id;
            }

            $rows[] = $row;
            $names[] = $name;
        }

        return ['rows' => $rows, 'names' => $names];
    }

    /**
     * El primer error del servicio de ajustes, con el nombre del producto en vez de su posición.
     *
     * @param  list<string>  $names
     */
    private function message(ValidationException $exception, array $names): string
    {
        foreach ($exception->errors() as $key => $messages) {
            $message = (string) ($messages[0] ?? 'El ajuste no se pudo aplicar.');

            if (preg_match('/^items\.(\d+)\./', (string) $key, $match) === 1 && isset($names[(int) $match[1]])) {
                return $names[(int) $match[1]].': '.$message;
            }

            return $message;
        }

        return 'El ajuste no se pudo aplicar.';
    }
}
