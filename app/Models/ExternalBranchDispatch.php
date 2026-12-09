<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Despacho de telemedicina solicitado por IntegraCorp: salida de inventario de una sucursal por lo
 * entregado a un paciente. Sus movimientos de inventario apuntan a este registro (referencia).
 *
 * @property list<array{inventory_id: int, product_id: int|null, name: string|null, requested: float, dispatched: float, shortfall: float, available_before: float|null, status: string, line_reference: string|null}> $lines
 */
class ExternalBranchDispatch extends Model
{
    public const LINE_DISPATCHED = 'despachado';

    public const LINE_PARTIAL = 'parcial';

    public const LINE_OUT_OF_STOCK = 'sin_existencia';

    public const LINE_NOT_FOUND = 'no_encontrado';

    protected $fillable = [
        'reference',
        'api_client_id',
        'branch_id',
        'context',
        'lines',
        'requested_total',
        'dispatched_total',
        'requested_by',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'context' => 'array',
            'lines' => 'array',
            'requested_total' => 'decimal:3',
            'dispatched_total' => 'decimal:3',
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
