<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dirección de entrega guardada en el expediente. Se guarda sola al crear un pedido con delivery.
 *
 * @property int $id
 * @property string|null $label
 * @property string|null $address
 * @property string|null $reference
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $recipient_name
 * @property string|null $recipient_phone
 * @property int $uses_count
 */
class WhatsappRecordAddress extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'whatsapp_customer_record_id',
        'label',
        'address',
        'reference',
        'latitude',
        'longitude',
        'recipient_name',
        'recipient_phone',
        'address_key',
        'uses_count',
        'last_used_at',
        'archived_at',
        'created_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'uses_count' => 'integer',
            'last_used_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<WhatsappCustomerRecord, $this>
     */
    public function record(): BelongsTo
    {
        return $this->belongsTo(WhatsappCustomerRecord::class, 'whatsapp_customer_record_id');
    }

    /**
     * @param  Builder<WhatsappRecordAddress>  $query
     * @return Builder<WhatsappRecordAddress>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function summary(): string
    {
        $text = filled($this->address) ? (string) $this->address : 'Ubicación enviada por WhatsApp';

        return $text.(filled($this->reference) ? ' · Ref.: '.$this->reference : '');
    }

    /**
     * Huella para no repetir la misma dirección: texto normalizado o, sin texto, la coordenada redondeada.
     */
    public static function keyFor(?string $address, mixed $latitude, mixed $longitude): string
    {
        $text = mb_strtolower(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', (string) $address)));

        if ($text !== '') {
            return hash('sha256', 'txt:'.$text);
        }

        return hash('sha256', 'geo:'.round((float) $latitude, 4).','.round((float) $longitude, 4));
    }
}
