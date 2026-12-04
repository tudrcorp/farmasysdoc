<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota de entrega o de recibido de un traslado de MENE GRANDE. Foto fija: no se edita, solo se anula.
 *
 * @property array<string, mixed> $payload
 */
class ProductTransferDocument extends Model
{
    public const TYPE_DELIVERY = 'entrega';

    public const TYPE_RECEIPT = 'recibido';

    public const STATUS_ACTIVE = 'vigente';

    public const STATUS_VOID = 'anulado';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_transfer_id',
        'order_id',
        'type',
        'sequence',
        'number',
        'status',
        'active_key',
        'issued_at',
        'issued_by',
        'reconstructed',
        'payload',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'issued_at' => 'datetime',
            'voided_at' => 'datetime',
            'reconstructed' => 'boolean',
            'payload' => 'array',
        ];
    }

    public static function prefixFor(string $type): string
    {
        return $type === self::TYPE_RECEIPT ? 'NR-' : 'NE-';
    }

    public static function titleFor(string $type): string
    {
        return $type === self::TYPE_RECEIPT ? 'Nota de recibido' : 'Nota de entrega';
    }

    public function title(): string
    {
        return self::titleFor($this->type);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function fileName(): string
    {
        return mb_strtolower(str_replace(' ', '-', $this->title())).'-'.$this->number.'.pdf';
    }

    /**
     * @return BelongsTo<ProductTransfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(ProductTransfer::class, 'product_transfer_id');
    }
}
