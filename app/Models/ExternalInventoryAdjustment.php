<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ajuste de inventario solicitado por IntegraCorp sobre una sucursal visible para su clave del API.
 * Los ajustes por producto quedan en `inventory_adjustments` (con su movimiento de inventario), como
 * cualquier ajuste de Farmadoc; aquí queda la referencia de IntegraCorp y el resultado.
 *
 * @property list<array{product_id: int, product_name: string, quantity_delta: float, quantity_before: float, quantity_after: float, unit_cost_snapshot: float, cost_was_missing: bool, category_id: int}> $lines
 */
class ExternalInventoryAdjustment extends Model
{
    protected $fillable = [
        'reference',
        'api_client_id',
        'branch_id',
        'reason',
        'notes',
        'lines',
        'requested_by',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lines' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<ApiClient, $this>
     */
    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }
}
