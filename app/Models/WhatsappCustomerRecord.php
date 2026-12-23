<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Expediente de una persona que escribe por WhatsApp: sus pacientes, documentos y direcciones.
 * Lo comparten todos los números de la misma persona (se une por cédula).
 *
 * @property int $id
 * @property string|null $full_name
 * @property string|null $document_type
 * @property string|null $document_number
 * @property int|null $client_id
 * @property list<string>|null $alternate_phones
 * @property string|null $notes
 */
class WhatsappCustomerRecord extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'full_name',
        'document_type',
        'document_number',
        'client_id',
        'alternate_phones',
        'notes',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'alternate_phones' => 'array',
        ];
    }

    /**
     * @return HasMany<WhatsappContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(WhatsappContact::class);
    }

    /**
     * @return HasMany<WhatsappRecordPatient, $this>
     */
    public function patients(): HasMany
    {
        return $this->hasMany(WhatsappRecordPatient::class);
    }

    /**
     * @return HasMany<WhatsappRecordDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(WhatsappRecordDocument::class);
    }

    /**
     * @return HasMany<WhatsappRecordAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(WhatsappRecordAddress::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function displayName(): string
    {
        if (filled($this->full_name)) {
            return (string) $this->full_name;
        }

        $contact = $this->relationLoaded('contacts') ? $this->contacts->first() : $this->contacts()->first();

        return $contact?->displayName() ?? 'Expediente #'.$this->getKey();
    }

    public function formattedDocument(): ?string
    {
        return filled($this->document_number) ? ($this->document_type ?: 'V').'-'.$this->document_number : null;
    }
}
