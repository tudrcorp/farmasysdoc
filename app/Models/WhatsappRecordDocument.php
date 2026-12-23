<?php

namespace App\Models;

use App\Enums\WhatsappRecordDocumentType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * Documento del expediente (cédula, récipe, informe…). El archivo vive en disco privado y se abre con
 * un enlace firmado de pocos minutos. No se borra: se archiva o queda reemplazado por uno más nuevo.
 *
 * @property int $id
 * @property int $whatsapp_customer_record_id
 * @property int|null $whatsapp_record_patient_id
 * @property WhatsappRecordDocumentType $type
 * @property string|null $title
 * @property string $disk
 * @property string $path
 * @property string|null $mime
 * @property \Illuminate\Support\Carbon|null $issued_at
 * @property \Illuminate\Support\Carbon|null $valid_until
 * @property \Illuminate\Support\Carbon|null $archived_at
 * @property int|null $replaced_by_id
 */
class WhatsappRecordDocument extends Model
{
    public const LINK_MINUTES = 10;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'whatsapp_customer_record_id',
        'whatsapp_record_patient_id',
        'type',
        'title',
        'disk',
        'path',
        'mime',
        'size',
        'original_name',
        'whatsapp_message_id',
        'whatsapp_conversation_id',
        'prescription_reading_id',
        'issued_at',
        'valid_until',
        'doctor_name',
        'notes',
        'source',
        'replaced_by_id',
        'archived_at',
        'archive_reason',
        'uploaded_by_user_id',
        'archived_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WhatsappRecordDocumentType::class,
            'issued_at' => 'date',
            'valid_until' => 'date',
            'archived_at' => 'datetime',
            'size' => 'integer',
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
     * @return BelongsTo<WhatsappRecordPatient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(WhatsappRecordPatient::class, 'whatsapp_record_patient_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /**
     * @return BelongsTo<WhatsappMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsappMessage::class, 'whatsapp_message_id');
    }

    /**
     * Vigentes: ni archivados ni reemplazados.
     *
     * @param  Builder<WhatsappRecordDocument>  $query
     * @return Builder<WhatsappRecordDocument>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('archived_at')->whereNull('replaced_by_id');
    }

    public function isCurrent(): bool
    {
        return $this->archived_at === null && $this->replaced_by_id === null;
    }

    public function isExpired(): bool
    {
        return $this->type->expires() && $this->valid_until !== null && $this->valid_until->endOfDay()->isPast();
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->archived_at !== null => 'Archivado',
            $this->replaced_by_id !== null => 'Reemplazado',
            $this->isExpired() => 'Vencido',
            default => 'Vigente',
        };
    }

    public function displayTitle(): string
    {
        return filled($this->title) ? (string) $this->title : $this->type->label();
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    /**
     * Enlace firmado y temporal para abrir el archivo (además exige sesión y permiso).
     */
    public function temporaryUrl(): string
    {
        return URL::temporarySignedRoute('whatsapp-agent.record-document', now()->addMinutes(self::LINK_MINUTES), ['document' => $this->getKey()]);
    }
}
