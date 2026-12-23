<?php

namespace App\Models;

use App\Enums\WhatsappRecordPatientRelationship;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Paciente dentro de un expediente: el mismo cliente o alguien para quien compra.
 *
 * @property int $id
 * @property int $whatsapp_customer_record_id
 * @property string $full_name
 * @property WhatsappRecordPatientRelationship $relationship
 * @property string|null $allergies
 * @property string|null $conditions
 * @property string|null $usual_treatment
 */
class WhatsappRecordPatient extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'whatsapp_customer_record_id',
        'full_name',
        'relationship',
        'document_type',
        'document_number',
        'birth_date',
        'allergies',
        'conditions',
        'usual_treatment',
        'notes',
        'archived_at',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'relationship' => WhatsappRecordPatientRelationship::class,
            'birth_date' => 'date',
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
     * @return HasMany<WhatsappRecordDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(WhatsappRecordDocument::class);
    }

    /**
     * @param  Builder<WhatsappRecordPatient>  $query
     * @return Builder<WhatsappRecordPatient>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function age(): ?int
    {
        return $this->birth_date?->age;
    }

    public function displayLabel(): string
    {
        return $this->full_name.($this->relationship !== WhatsappRecordPatientRelationship::Holder ? ' ('.$this->relationship->label().')' : '');
    }
}
