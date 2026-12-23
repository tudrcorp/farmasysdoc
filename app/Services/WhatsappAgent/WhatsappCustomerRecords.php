<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappRecordDocumentType;
use App\Enums\WhatsappRecordPatientRelationship;
use App\Models\PrescriptionReading;
use App\Models\User;
use App\Models\WhatsappContact;
use App\Models\WhatsappConversation;
use App\Models\WhatsappCustomerRecord;
use App\Models\WhatsappMessage;
use App\Models\WhatsappRecordAddress;
use App\Models\WhatsappRecordDocument;
use App\Models\WhatsappRecordPatient;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Expediente del cliente de la bandeja WhatsApp: lo que entregó una vez (cédula, récipes, informes,
 * direcciones, alergias…) queda guardado para no volver a pedírselo.
 *
 * - Solo para los casos derivados desde Sol2 / Sol3 (Tu Dr. En Casa) por la API de derivaciones
 *   ({@see ExternalWhatsappHandoffReceiver}); las conversaciones propias del asistente no llevan expediente.
 * - Un expediente por persona: lo comparten sus números (se une por cédula).
 * - Los documentos del chat se archivan sin copiar el archivo (ya está en disco privado).
 * - Nada se borra: un documento se archiva con motivo o queda reemplazado por uno más nuevo.
 * - Cada carga, cambio y archivado queda en Auditoría y trazas.
 */
final class WhatsappCustomerRecords
{
    public const MENU_KEY = 'whatsapp_customer_records';

    public const RECIPE_VALID_DAYS = 30;

    public const MAX_UPLOAD_KB = 12288;

    public const DIRECTORY = 'whatsapp-agent/records';

    /**
     * Tipos de los que vale solo el último (la cédula nueva reemplaza a la anterior del mismo paciente).
     *
     * @var list<WhatsappRecordDocumentType>
     */
    private const SINGLE_CURRENT = [WhatsappRecordDocumentType::IdCard, WhatsappRecordDocumentType::Insurance];

    /**
     * ¿La conversación es un caso derivado desde Sol2 / Sol3? Solo esas llevan expediente.
     */
    public static function appliesTo(?WhatsappConversation $conversation): bool
    {
        if (! $conversation instanceof WhatsappConversation) {
            return false;
        }

        $state = $conversation->state ?? [];

        return ($state[WhatsappConversation::AGENT_LOCK_KEY] ?? null) === ExternalWhatsappHandoffReceiver::SOURCE
            || filled($state['sol2_reference'] ?? null);
    }

    /**
     * Línea de Tu Dr. En Casa desde la que llegó el caso («Sol2», «Sol3»…), para mostrarla.
     */
    public static function lineLabel(?WhatsappConversation $conversation): string
    {
        $line = (string) (($conversation?->state ?? [])['sol_line'] ?? '');

        return preg_match('/^sol\d{0,2}$/i', $line) === 1 ? Str::ucfirst(Str::lower($line)) : 'Sol2 / Sol3';
    }

    /**
     * Expediente del contacto, sin crearlo (para mostrar sin escribir en la base).
     */
    public function peek(?WhatsappContact $contact): ?WhatsappCustomerRecord
    {
        if (! $contact instanceof WhatsappContact) {
            return null;
        }

        return $contact->whatsapp_customer_record_id !== null ? $contact->customerRecord : null;
    }

    /**
     * Otro expediente con la misma cédula que este contacto todavía no tiene unido. La cédula la dice el
     * propio cliente: nunca se une sola (sería mostrar datos médicos de otra persona); el analista confirma.
     */
    public function possibleMatch(?WhatsappContact $contact): ?WhatsappCustomerRecord
    {
        if (! $contact instanceof WhatsappContact) {
            return null;
        }

        $match = $this->findByDocument($contact->document_type, $contact->document_number);

        return $match instanceof WhatsappCustomerRecord && (int) $match->getKey() !== (int) $contact->whatsapp_customer_record_id ? $match : null;
    }

    /**
     * El analista confirmó que este número es de la persona del otro expediente: lo une. Si el contacto ya tenía
     * un expediente con documentos, no se mezclan (se rechaza para no perder ni cruzar información).
     *
     * @throws ValidationException
     */
    public function linkContact(WhatsappContact $contact, WhatsappCustomerRecord $record, User $actor): void
    {
        DB::transaction(function () use ($contact, $record, $actor): void {
            $contact = WhatsappContact::query()->lockForUpdate()->findOrFail($contact->getKey());
            $current = $contact->whatsapp_customer_record_id !== null ? WhatsappCustomerRecord::query()->find($contact->whatsapp_customer_record_id) : null;

            if ($current instanceof WhatsappCustomerRecord && (int) $current->getKey() !== (int) $record->getKey()
                && ($current->documents()->exists() || $current->addresses()->exists() || $current->patients()->where('relationship', '!=', WhatsappRecordPatientRelationship::Holder->value)->exists())) {
                throw ValidationException::withMessages(['record' => 'Este número ya tiene su propio expediente con información. Para no mezclar datos de dos personas, pida a un administrador que los revise.']);
            }

            $contact->forceFill(['whatsapp_customer_record_id' => $record->getKey()])->save();

            $this->audit('whatsapp_record_contact_linked', 'Expediente WhatsApp · Número '.$contact->localPhone().' unido por confirmación del analista', $record, $actor, ['contact_id' => $contact->getKey(), 'previous_record_id' => $current?->getKey()]);
        });
    }

    /**
     * Expediente del contacto; lo crea si no tiene. Completa lo que falte con los datos del contacto (nombre,
     * cédula, cliente de caja) y crea al paciente titular. No se une a otro por cédula: eso lo confirma el analista.
     */
    public function forContact(WhatsappContact $contact, ?User $actor = null): WhatsappCustomerRecord
    {
        return DB::transaction(function () use ($contact, $actor): WhatsappCustomerRecord {
            $contact = WhatsappContact::query()->lockForUpdate()->findOrFail($contact->getKey());

            $record = $contact->whatsapp_customer_record_id !== null
                ? WhatsappCustomerRecord::query()->lockForUpdate()->find($contact->whatsapp_customer_record_id)
                : null;

            if (! $record instanceof WhatsappCustomerRecord) {
                $record = WhatsappCustomerRecord::query()->create([
                    'full_name' => $contact->full_name,
                    'document_type' => $contact->document_type,
                    'document_number' => $contact->document_number,
                    'client_id' => $contact->client_id,
                    'created_by_user_id' => $actor?->getKey(),
                ]);

                $this->audit('whatsapp_record_created', 'Expediente WhatsApp creado', $record, $actor);
            }

            $record->forceFill(array_filter([
                'full_name' => blank($record->full_name) ? $contact->full_name : null,
                'document_type' => blank($record->document_number) && filled($contact->document_number) ? ($contact->document_type ?: 'V') : null,
                'document_number' => blank($record->document_number) ? $contact->document_number : null,
                'client_id' => $record->client_id === null ? $contact->client_id : null,
            ], fn (mixed $value): bool => filled($value)));

            if ($record->isDirty()) {
                $record->save();
            }

            if ((int) $contact->whatsapp_customer_record_id !== (int) $record->getKey()) {
                $contact->forceFill(['whatsapp_customer_record_id' => $record->getKey()])->save();
            }

            $this->ensureHolder($record, $actor);

            return $record->refresh();
        });
    }

    /**
     * Archiva en el expediente una foto o PDF que el cliente mandó por el chat. Si ya estaba, devuelve el mismo.
     *
     * @param  array{title?: string|null, issued_at?: string|null, valid_until?: string|null, doctor_name?: string|null, notes?: string|null, prescription_reading_id?: int|null}  $extra
     *
     * @throws ValidationException
     */
    public function fileMessage(
        WhatsappMessage $message,
        WhatsappRecordDocumentType $type,
        ?int $patientId = null,
        ?User $actor = null,
        string $source = 'chat',
        array $extra = [],
    ): WhatsappRecordDocument {
        if (! $message->hasStoredMedia()) {
            throw ValidationException::withMessages(['message' => 'El archivo de este mensaje todavía no se descargó. Intente en un momento.']);
        }

        $conversation = $message->conversation()->with('contact')->firstOrFail();

        if (! self::appliesTo($conversation)) {
            throw ValidationException::withMessages(['message' => 'El expediente es solo para los casos derivados desde Sol2 o Sol3.']);
        }

        $record = $this->forContact($conversation->contact, $actor);

        $existing = WhatsappRecordDocument::query()
            ->where('whatsapp_customer_record_id', $record->getKey())
            ->where('whatsapp_message_id', $message->getKey())
            ->first();

        if ($existing instanceof WhatsappRecordDocument) {
            return $existing;
        }

        $patientId = $this->patientIdFor($record, $patientId);
        $disk = Storage::disk(WhatsappMessage::MEDIA_DISK);
        $path = (string) $message->media_path;

        try {
            return $this->createDocument($record, [
                'whatsapp_record_patient_id' => $patientId,
                'type' => $type,
                'title' => $extra['title'] ?? null,
                'disk' => WhatsappMessage::MEDIA_DISK,
                'path' => $path,
                'mime' => $message->media_mime,
                'size' => $disk->exists($path) ? $disk->size($path) : null,
                'original_name' => is_string($message->meta['file_name'] ?? null) ? mb_substr($message->meta['file_name'], 0, 160) : null,
                'whatsapp_message_id' => $message->getKey(),
                'whatsapp_conversation_id' => $conversation->getKey(),
                'prescription_reading_id' => $extra['prescription_reading_id'] ?? null,
                'issued_at' => $extra['issued_at'] ?? null,
                'valid_until' => $extra['valid_until'] ?? null,
                'doctor_name' => $extra['doctor_name'] ?? null,
                'notes' => $extra['notes'] ?? null,
                'source' => $source,
            ], $actor, $message->created_at);
        } catch (QueryException $exception) {
            $raced = WhatsappRecordDocument::query()
                ->where('whatsapp_customer_record_id', $record->getKey())
                ->where('whatsapp_message_id', $message->getKey())
                ->first();

            if ($raced instanceof WhatsappRecordDocument) {
                return $raced;
            }

            throw $exception;
        }
    }

    /**
     * El asistente leyó un récipe: entra solo al expediente con médico, fecha y vigencia. Nunca corta el flujo.
     */
    public function fileRecipeReading(PrescriptionReading $reading): ?WhatsappRecordDocument
    {
        try {
            if (! $reading->isRecipe() || $reading->whatsapp_message_id === null) {
                return null;
            }

            $message = WhatsappMessage::query()->find($reading->whatsapp_message_id);

            if (! $message instanceof WhatsappMessage || ! $message->hasStoredMedia() || ! self::appliesTo($message->conversation)) {
                return null;
            }

            $issued = $this->parseDate($reading->prescription_date);

            return $this->fileMessage($message, WhatsappRecordDocumentType::Recipe, null, null, 'asistente', [
                'issued_at' => $issued?->toDateString(),
                'doctor_name' => $reading->doctor_name ? mb_substr((string) $reading->doctor_name, 0, 160) : null,
                'prescription_reading_id' => $reading->getKey(),
                'notes' => method_exists($reading, 'summaryLine') ? mb_substr((string) $reading->summaryLine(), 0, 1000) : null,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Expediente WhatsApp: no se pudo archivar el récipe leído', ['reading_id' => $reading->getKey(), 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Archivo que llegó de Sol2 antes de la derivación: entra al expediente para que el analista lo clasifique.
     */
    public function fileSol2Attachment(WhatsappMessage $message): ?WhatsappRecordDocument
    {
        try {
            return $this->fileMessage($message, WhatsappRecordDocumentType::Other, null, null, 'sol2', [
                'title' => 'Enviado a Sol2 · por clasificar',
                'notes' => filled($message->body) ? mb_substr((string) $message->body, 0, 1000) : null,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Expediente WhatsApp: no se pudo archivar el archivo de Sol2', ['message_id' => $message->getKey(), 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * El analista sube un documento directamente al expediente. El archivo ya lo guardó el campo de
     * subida en el disco privado; si algo falla al registrarlo, se borra para no dejar huérfanos.
     *
     * @param  array{title?: string|null, issued_at?: string|null, valid_until?: string|null, doctor_name?: string|null, notes?: string|null}  $extra
     */
    public function attachStoredFile(
        WhatsappCustomerRecord $record,
        string $path,
        ?string $originalName,
        WhatsappRecordDocumentType $type,
        ?int $patientId,
        User $actor,
        array $extra = [],
    ): WhatsappRecordDocument {
        $disk = Storage::disk(WhatsappMessage::MEDIA_DISK);

        if ($path === '' || str_contains($path, '..') || ! str_starts_with($path, self::DIRECTORY.'/') || ! $disk->exists($path)) {
            throw ValidationException::withMessages(['file' => 'No se recibió el archivo. Vuelva a subirlo.']);
        }

        // Solo un archivo recién subido y que no pertenezca ya a otro documento: nunca se reutiliza (ni se borra) uno ajeno.
        if (WhatsappRecordDocument::query()->where('path', $path)->exists() || $disk->lastModified($path) < now()->subHours(6)->getTimestamp()) {
            throw ValidationException::withMessages(['file' => 'Ese archivo no es una subida nueva. Vuelva a seleccionarlo.']);
        }

        try {
            return $this->createDocument($record, [
                'whatsapp_record_patient_id' => $this->patientIdFor($record, $patientId),
                'type' => $type,
                'title' => filled($extra['title'] ?? null) ? mb_substr(trim((string) $extra['title']), 0, 160) : null,
                'disk' => WhatsappMessage::MEDIA_DISK,
                'path' => $path,
                'mime' => $disk->mimeType($path) ?: null,
                'size' => $disk->size($path),
                'original_name' => filled($originalName) ? mb_substr(basename((string) $originalName), 0, 160) : null,
                'issued_at' => $extra['issued_at'] ?? null,
                'valid_until' => $extra['valid_until'] ?? null,
                'doctor_name' => filled($extra['doctor_name'] ?? null) ? mb_substr(trim((string) $extra['doctor_name']), 0, 160) : null,
                'notes' => $this->cleanText($extra['notes'] ?? null),
                'source' => 'manual',
            ], $actor, now());
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }
    }

    /**
     * Corrige el tipo, el paciente o las fechas de un documento (por ejemplo, el que llegó de Sol2 sin clasificar).
     *
     * @param  array{type: string, whatsapp_record_patient_id?: int|null, title?: string|null, issued_at?: string|null, valid_until?: string|null, doctor_name?: string|null, notes?: string|null}  $data
     */
    public function updateDocument(WhatsappRecordDocument $document, array $data, User $actor): WhatsappRecordDocument
    {
        return DB::transaction(function () use ($document, $data, $actor): WhatsappRecordDocument {
            $document = WhatsappRecordDocument::query()->lockForUpdate()->findOrFail($document->getKey());
            $type = WhatsappRecordDocumentType::from($data['type']);
            $record = $document->record;

            $document->forceFill([
                'type' => $type,
                'whatsapp_record_patient_id' => $this->patientIdFor($record, isset($data['whatsapp_record_patient_id']) ? (int) $data['whatsapp_record_patient_id'] : null),
                'title' => filled($data['title'] ?? null) ? mb_substr(trim((string) $data['title']), 0, 160) : null,
                'issued_at' => $data['issued_at'] ?? null,
                'valid_until' => $type->expires() ? ($data['valid_until'] ?? $this->defaultValidUntil($data['issued_at'] ?? null, $document->created_at)) : null,
                'doctor_name' => filled($data['doctor_name'] ?? null) ? mb_substr(trim((string) $data['doctor_name']), 0, 160) : null,
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
            ]);

            $changes = array_keys($document->getDirty());
            $document->save();
            $this->replacePrevious($document);

            $this->audit('whatsapp_record_document_updated', 'Expediente WhatsApp · Documento corregido: '.$document->displayTitle(), $record, $actor, ['document_id' => $document->getKey(), 'fields' => $changes]);

            return $document->refresh();
        });
    }

    /**
     * Archiva un documento (no se borra). Exige motivo.
     *
     * @throws ValidationException
     */
    public function archive(WhatsappRecordDocument $document, string $reason, User $actor): void
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indique por qué se archiva el documento.']);
        }

        $document->forceFill([
            'archived_at' => now(),
            'archive_reason' => mb_substr($reason, 0, 500),
            'archived_by_user_id' => $actor->getKey(),
        ])->save();

        $this->audit('whatsapp_record_document_archived', 'Expediente WhatsApp · Documento archivado: '.$document->displayTitle(), $document->record, $actor, ['document_id' => $document->getKey(), 'reason' => $reason]);
    }

    /**
     * Guarda (o vuelve a usar) la dirección de entrega de la conversación en el expediente.
     */
    public function rememberAddress(WhatsappConversation $conversation, ?User $actor = null, bool $countUse = true): ?WhatsappRecordAddress
    {
        if (! self::appliesTo($conversation) || (blank($conversation->delivery_address) && $conversation->delivery_latitude === null)) {
            return null;
        }

        try {
            $record = $this->forContact($conversation->contact, $actor);
            $key = WhatsappRecordAddress::keyFor($conversation->delivery_address, $conversation->delivery_latitude, $conversation->delivery_longitude);

            return DB::transaction(function () use ($record, $key, $conversation, $actor, $countUse): WhatsappRecordAddress {
                $address = WhatsappRecordAddress::query()
                    ->where('whatsapp_customer_record_id', $record->getKey())
                    ->where('address_key', $key)
                    ->lockForUpdate()
                    ->first();

                $address ??= new WhatsappRecordAddress([
                    'whatsapp_customer_record_id' => $record->getKey(),
                    'address_key' => $key,
                    'created_by_user_id' => $actor?->getKey(),
                ]);

                $address->forceFill([
                    'address' => filled($conversation->delivery_address) ? mb_substr((string) $conversation->delivery_address, 0, 500) : $address->address,
                    'reference' => filled($conversation->delivery_reference) ? mb_substr((string) $conversation->delivery_reference, 0, 255) : $address->reference,
                    'latitude' => $conversation->delivery_latitude ?? $address->latitude,
                    'longitude' => $conversation->delivery_longitude ?? $address->longitude,
                    'recipient_name' => filled($conversation->delivery_recipient_name) ? mb_substr((string) $conversation->delivery_recipient_name, 0, 160) : $address->recipient_name,
                    'recipient_phone' => filled($conversation->delivery_recipient_phone) ? mb_substr((string) $conversation->delivery_recipient_phone, 0, 30) : $address->recipient_phone,
                    'uses_count' => $address->exists && ! $countUse ? (int) $address->uses_count : (int) $address->uses_count + 1,
                    'last_used_at' => $address->exists && ! $countUse ? $address->last_used_at : ($conversation->closed_at ?? now()),
                    'archived_at' => null,
                ])->save();

                return $address;
            });
        } catch (Throwable $exception) {
            Log::warning('Expediente WhatsApp: no se pudo guardar la dirección', ['conversation_id' => $conversation->getKey(), 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Crea o actualiza un paciente del expediente.
     *
     * @param  array{full_name: string, relationship: string, document_type?: string|null, document_number?: string|null, birth_date?: string|null, allergies?: string|null, conditions?: string|null, usual_treatment?: string|null, notes?: string|null}  $data
     */
    public function savePatient(WhatsappCustomerRecord $record, array $data, User $actor, ?WhatsappRecordPatient $patient = null): WhatsappRecordPatient
    {
        $values = [
            'full_name' => Str::of((string) $data['full_name'])->squish()->limit(160, '')->toString(),
            'relationship' => WhatsappRecordPatientRelationship::from($data['relationship']),
            'document_type' => filled($data['document_number'] ?? null) ? ($data['document_type'] ?? 'V') : null,
            'document_number' => filled($data['document_number'] ?? null) ? (string) preg_replace('/\D+/', '', (string) $data['document_number']) : null,
            'birth_date' => $data['birth_date'] ?? null,
            'allergies' => $this->cleanText($data['allergies'] ?? null),
            'conditions' => $this->cleanText($data['conditions'] ?? null),
            'usual_treatment' => $this->cleanText($data['usual_treatment'] ?? null),
            'notes' => $this->cleanText($data['notes'] ?? null),
            'updated_by_user_id' => $actor->getKey(),
        ];

        if ($patient instanceof WhatsappRecordPatient) {
            $patient->forceFill($values);
            $changes = array_keys($patient->getDirty());
            $patient->save();
            $this->audit('whatsapp_record_patient_updated', 'Expediente WhatsApp · Paciente actualizado: '.$patient->full_name, $record, $actor, ['patient_id' => $patient->getKey(), 'fields' => $changes]);

            return $patient;
        }

        $patient = $record->patients()->create([...$values, 'created_by_user_id' => $actor->getKey()]);
        $this->audit('whatsapp_record_patient_created', 'Expediente WhatsApp · Paciente agregado: '.$patient->full_name, $record, $actor, ['patient_id' => $patient->getKey()]);

        return $patient;
    }

    /**
     * Lo que ya se tiene del cliente, para el panel de la bandeja y la página del expediente.
     *
     * @return array{
     *     exists: bool,
     *     record_id: ?int,
     *     has_id_card: bool,
     *     valid_recipe: ?array{until: ?string, doctor: ?string, patient: ?string},
     *     expired_recipe: ?array{until: ?string},
     *     patients: list<array<string, mixed>>,
     *     documents: list<array<string, mixed>>,
     *     addresses: list<array<string, mixed>>,
     *     documents_total: int,
     * }
     */
    public function summary(?WhatsappCustomerRecord $record): array
    {
        $empty = ['exists' => false, 'record_id' => null, 'has_id_card' => false, 'valid_recipe' => null, 'expired_recipe' => null, 'patients' => [], 'documents' => [], 'addresses' => [], 'documents_total' => 0];

        if (! $record instanceof WhatsappCustomerRecord) {
            return $empty;
        }

        $documents = $record->documents()->current()->with('patient:id,full_name')->latest('created_at')->latest('id')->limit(60)->get();
        $recipes = $documents->filter(fn (WhatsappRecordDocument $document): bool => $document->type === WhatsappRecordDocumentType::Recipe);
        $valid = $recipes->first(fn (WhatsappRecordDocument $document): bool => ! $document->isExpired());
        $expired = $valid === null ? $recipes->first() : null;

        return [
            'exists' => true,
            'record_id' => (int) $record->getKey(),
            'has_id_card' => $documents->contains(fn (WhatsappRecordDocument $document): bool => $document->type === WhatsappRecordDocumentType::IdCard),
            'valid_recipe' => $valid ? ['until' => $valid->valid_until?->format('d/m/Y'), 'doctor' => $valid->doctor_name, 'patient' => $valid->patient?->full_name] : null,
            'expired_recipe' => $expired ? ['until' => $expired->valid_until?->format('d/m/Y')] : null,
            'patients' => $record->patients()->active()->orderByRaw("CASE WHEN relationship = 'titular' THEN 0 ELSE 1 END")->orderBy('full_name')->get()
                ->map(fn (WhatsappRecordPatient $patient): array => [
                    'id' => (int) $patient->getKey(),
                    'name' => $patient->full_name,
                    'relationship' => $patient->relationship->label(),
                    'is_holder' => $patient->relationship === WhatsappRecordPatientRelationship::Holder,
                    'age' => $patient->age(),
                    'allergies' => $patient->allergies,
                    'conditions' => $patient->conditions,
                    'usual_treatment' => $patient->usual_treatment,
                ])->all(),
            'documents' => $documents->take(8)->map(fn (WhatsappRecordDocument $document): array => [
                'id' => (int) $document->getKey(),
                'type' => $document->type->value,
                'label' => $document->type->shortLabel(),
                'icon' => $document->type->icon(),
                'title' => $document->displayTitle(),
                'patient' => $document->patient?->full_name,
                'date' => $document->created_at?->format('d/m/Y'),
                'valid_until' => $document->valid_until?->format('d/m/Y'),
                'expired' => $document->isExpired(),
            ])->values()->all(),
            'addresses' => $record->addresses()->active()->orderByDesc('last_used_at')->limit(5)->get()
                ->map(fn (WhatsappRecordAddress $address): array => [
                    'id' => (int) $address->getKey(),
                    'summary' => $address->summary(),
                    'recipient' => $address->recipient_name,
                    'uses' => $address->uses_count,
                ])->all(),
            'documents_total' => $documents->count(),
        ];
    }

    public function recordView(WhatsappRecordDocument $document, User $user): void
    {
        $this->audit('whatsapp_record_document_viewed', 'Expediente WhatsApp · Documento consultado: '.$document->displayTitle(), $document->record, $user, ['document_id' => $document->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createDocument(WhatsappCustomerRecord $record, array $attributes, ?User $actor, ?CarbonInterface $receivedAt): WhatsappRecordDocument
    {
        return DB::transaction(function () use ($record, $attributes, $actor, $receivedAt): WhatsappRecordDocument {
            /** @var WhatsappRecordDocumentType $type */
            $type = $attributes['type'];

            if ($type->expires() && blank($attributes['valid_until'] ?? null)) {
                $attributes['valid_until'] = $this->defaultValidUntil($attributes['issued_at'] ?? null, $receivedAt);
            }

            if (! $type->expires()) {
                $attributes['valid_until'] = null;
            }

            $document = WhatsappRecordDocument::query()->create([
                ...$attributes,
                'whatsapp_customer_record_id' => $record->getKey(),
                'uploaded_by_user_id' => $actor?->getKey(),
            ]);

            $this->replacePrevious($document);

            $this->audit(
                'whatsapp_record_document_added',
                'Expediente WhatsApp · '.$type->label().' agregado'.($actor === null ? ' automáticamente' : ''),
                $record,
                $actor,
                ['document_id' => $document->getKey(), 'source' => $attributes['source'] ?? null, 'message_id' => $attributes['whatsapp_message_id'] ?? null],
            );

            return $document;
        });
    }

    /**
     * La cédula o el carnet nuevo de un paciente deja al anterior como «reemplazado».
     */
    private function replacePrevious(WhatsappRecordDocument $document): void
    {
        if (! in_array($document->type, self::SINGLE_CURRENT, true) || ! $document->isCurrent()) {
            return;
        }

        WhatsappRecordDocument::query()
            ->where('whatsapp_customer_record_id', $document->whatsapp_customer_record_id)
            ->where('type', $document->type->value)
            ->where(fn ($query) => $document->whatsapp_record_patient_id === null
                ? $query->whereNull('whatsapp_record_patient_id')
                : $query->where('whatsapp_record_patient_id', $document->whatsapp_record_patient_id))
            ->whereKeyNot($document->getKey())
            ->whereNull('archived_at')
            ->whereNull('replaced_by_id')
            ->update(['replaced_by_id' => $document->getKey(), 'updated_at' => now()]);
    }

    private function defaultValidUntil(?string $issuedAt, ?CarbonInterface $receivedAt): string
    {
        $base = $this->parseDate($issuedAt) ?? CarbonImmutable::instance($receivedAt ?? now());

        return $base->addDays(self::RECIPE_VALID_DAYS)->toDateString();
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);

            return $date->isFuture() && $date->diffInDays(now()) > 2 ? null : $date;
        } catch (Throwable) {
            return null;
        }
    }

    private function findByDocument(?string $type, ?string $number): ?WhatsappCustomerRecord
    {
        $number = (string) preg_replace('/\D+/', '', (string) $number);

        if ($number === '') {
            return null;
        }

        return WhatsappCustomerRecord::query()
            ->where('document_number', $number)
            ->when(filled($type), fn ($query) => $query->where(fn ($inner) => $inner->whereNull('document_type')->orWhere('document_type', $type)))
            ->orderBy('id')
            ->first()
            ?? WhatsappContact::query()
                ->where('document_number', $number)
                ->whereNotNull('whatsapp_customer_record_id')
                ->orderBy('id')
                ->first()?->customerRecord;
    }

    private function ensureHolder(WhatsappCustomerRecord $record, ?User $actor): void
    {
        if (blank($record->full_name) || $record->patients()->where('relationship', WhatsappRecordPatientRelationship::Holder->value)->exists()) {
            return;
        }

        $record->patients()->create([
            'full_name' => $record->full_name,
            'relationship' => WhatsappRecordPatientRelationship::Holder,
            'document_type' => $record->document_type,
            'document_number' => $record->document_number,
            'created_by_user_id' => $actor?->getKey(),
        ]);
    }

    /**
     * Paciente válido del expediente o, si no se eligió, el titular.
     */
    private function patientIdFor(WhatsappCustomerRecord $record, ?int $patientId): ?int
    {
        if ($patientId !== null && $record->patients()->whereKey($patientId)->exists()) {
            return $patientId;
        }

        $holder = $record->patients()->where('relationship', WhatsappRecordPatientRelationship::Holder->value)->value('id');

        return $holder !== null ? (int) $holder : null;
    }

    private function cleanText(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? mb_substr($text, 0, 2000) : null;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function audit(string $event, string $description, ?WhatsappCustomerRecord $record, ?User $actor, array $properties = []): void
    {
        if (! $record instanceof WhatsappCustomerRecord) {
            return;
        }

        AuditLogger::record(
            $event,
            $description,
            WhatsappCustomerRecord::class,
            $record->getKey(),
            $record->full_name ?: 'Expediente #'.$record->getKey(),
            ['module' => 'whatsapp_agent', ...$properties],
            user: $actor,
        );
    }
}
