<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Falla de existencia: desde la caja registradora (producto con stock 0) o informada por IntegraCorp
 * (telemedicina: al recetar o al entregar un medicamento sin existencia suficiente en la sucursal).
 *
 * @property-read Branch $branch
 * @property-read Product $product
 * @property-read User $user
 */
class InventoryStockFailure extends Model
{
    protected $table = 'fallas_existencia';

    public const ORIGIN_POS = 'CAJA';

    public const ORIGIN_TELEMEDICINE = 'TELEMEDICINA';

    public const STAGE_PRESCRIPTION = 'RECETA';

    public const STAGE_DELIVERY = 'ENTREGA';

    public const REVIEW_PENDING = 'PENDIENTE';

    public const REVIEW_DONE = 'REVISADA';

    /** @var array<string, string> */
    public const REASONS = [
        'SIN_EXISTENCIA' => 'Sin existencia',
        'EXISTENCIA_INSUFICIENTE' => 'Existencia insuficiente',
        'NO_EXISTE' => 'No está en el inventario',
        'AGREGADO_MANUAL' => 'Agregado a mano',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'origin',
        'external_reference',
        'api_client_id',
        'branch_id',
        'product_id',
        'user_id',
        'product_code',
        'product_name',
        'quantity',
        'reason',
        'stage',
        'requested_quantity',
        'is_covered',
        'case_code',
        'patient_name',
        'patient_identification',
        'doctor_name',
        'service_order',
        'reported_by',
        'occurred_at',
        'review_status',
        'reviewed_at',
        'reviewed_by',
        'review_notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'requested_quantity' => 'decimal:3',
            'is_covered' => 'boolean',
            'occurred_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function isFromTelemedicine(): bool
    {
        return $this->origin === self::ORIGIN_TELEMEDICINE;
    }

    public static function originLabel(?string $origin): string
    {
        return $origin === self::ORIGIN_TELEMEDICINE ? 'Telemedicina (IntegraCorp)' : 'Caja';
    }

    public static function reasonLabel(?string $reason): string
    {
        return self::REASONS[(string) $reason] ?? ($reason ?: '—');
    }

    public static function stageLabel(?string $stage): string
    {
        return match ($stage) {
            self::STAGE_PRESCRIPTION => 'Al recetar',
            self::STAGE_DELIVERY => 'Al entregar',
            default => '—',
        };
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
