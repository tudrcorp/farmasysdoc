<?php

namespace App\Services\Inventory;

use App\Models\ApiClient;
use App\Models\Branch;
use App\Models\Inventory;
use App\Models\InventoryStockFailure;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Registra en «Fallas de existencia» las fallas de telemedicina que informa IntegraCorp.
 *
 * - Idempotente por referencia (IC-FALLA-{id}): la primera vez crea, las siguientes solo actualizan la
 *   revisión (IntegraCorp es la fuente; los datos del evento no cambian).
 * - El producto solo se liga si existe y pertenece a la sucursal; si no, queda el nombre (medicamento
 *   agregado a mano en la consulta).
 */
final class ExternalStockFailureRegistrar
{
    /**
     * @param  array<string, mixed>  $data  datos validados
     * @return array{failure: InventoryStockFailure, created: bool}
     */
    public function register(array $data, Branch $branch, ?ApiClient $client): array
    {
        $existing = InventoryStockFailure::query()->where('external_reference', $data['reference'])->first();

        if ($existing instanceof InventoryStockFailure) {
            return ['failure' => $this->updateReview($existing, $data), 'created' => false];
        }

        $productId = $this->productId($data, $branch);

        try {
            $failure = DB::transaction(fn (): InventoryStockFailure => InventoryStockFailure::query()->create([
                'origin' => InventoryStockFailure::ORIGIN_TELEMEDICINE,
                'external_reference' => $data['reference'],
                'api_client_id' => $client?->getKey(),
                'branch_id' => $branch->getKey(),
                'product_id' => $productId,
                'user_id' => null,
                'product_code' => $this->productCode($productId),
                'product_name' => mb_substr(trim((string) $data['product_name']), 0, 255),
                'quantity' => round(max(0.0, (float) ($data['existence'] ?? 0)), 3),
                'reason' => $data['reason'],
                'stage' => $data['stage'],
                'requested_quantity' => isset($data['requested_quantity']) ? round((float) $data['requested_quantity'], 3) : null,
                'is_covered' => isset($data['is_covered']) ? (bool) $data['is_covered'] : null,
                'case_code' => $data['case_code'] ?? null,
                'patient_name' => $data['patient_name'] ?? null,
                'patient_identification' => $data['patient_identification'] ?? null,
                'doctor_name' => $data['doctor_name'] ?? null,
                'service_order' => $data['service_order'] ?? null,
                'reported_by' => $data['reported_by'] ?? null,
                'occurred_at' => $data['occurred_at'] ?? null,
                'review_status' => $data['review_status'] ?? InventoryStockFailure::REVIEW_PENDING,
                'reviewed_at' => $data['reviewed_at'] ?? null,
                'reviewed_by' => $data['reviewed_by'] ?? null,
                'review_notes' => $data['review_notes'] ?? null,
            ]));
        } catch (QueryException $exception) {
            // Dos envíos simultáneos con la misma referencia: gana el primero.
            $existing = InventoryStockFailure::query()->where('external_reference', $data['reference'])->first();

            if ($existing instanceof InventoryStockFailure) {
                return ['failure' => $this->updateReview($existing, $data), 'created' => false];
            }

            throw $exception;
        }

        return ['failure' => $failure, 'created' => true];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateReview(InventoryStockFailure $failure, array $data): InventoryStockFailure
    {
        if (! array_key_exists('review_status', $data) || $data['review_status'] === null) {
            return $failure;
        }

        $failure->forceFill([
            'review_status' => $data['review_status'],
            'reviewed_at' => $data['reviewed_at'] ?? null,
            'reviewed_by' => $data['reviewed_by'] ?? null,
            'review_notes' => $data['review_notes'] ?? null,
        ]);

        if ($failure->isDirty()) {
            $failure->save();
        }

        return $failure;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function productId(array $data, Branch $branch): ?int
    {
        $inventoryId = (int) ($data['inventory_id'] ?? 0);

        if ($inventoryId > 0) {
            $productId = Inventory::query()->whereKey($inventoryId)->where('branch_id', $branch->getKey())->value('product_id');

            if ($productId !== null) {
                return (int) $productId;
            }
        }

        $productId = (int) ($data['product_id'] ?? 0);

        return $productId > 0 && Product::query()->whereKey($productId)->exists() ? $productId : null;
    }

    private function productCode(?int $productId): string
    {
        $product = $productId !== null ? Product::query()->find($productId) : null;

        return $product instanceof Product
            ? PosInventoryStockFailureRegistrar::resolveProductCode($product)
            : 'TELEMEDICINA';
    }
}
