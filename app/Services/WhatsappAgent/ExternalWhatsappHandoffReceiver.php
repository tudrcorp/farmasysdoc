<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappConversationEventType;
use App\Enums\WhatsappConversationHandler;
use App\Enums\WhatsappConversationStatus;
use App\Enums\WhatsappMessageAuthor;
use App\Enums\WhatsappMessageType;
use App\Models\ApiClient;
use App\Models\WhatsappContact;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\Audit\AuditLogger;
use App\Support\WhatsappAgent\WhatsappAnalystSchedule;
use App\Support\WhatsappAgent\WhatsappPhoneNumber;
use finfo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Recibe en la Bandeja de WhatsApp los casos que deriva Sol2 (bot de Tu Dr. En Casa) desde «Gestión de medicamentos».
 *
 * El caso queda esperando analista y bloqueado para el asistente: lo atiende solo un analista, que le escribe al
 * cliente desde el número de Farmadoc. Es idempotente: la referencia del caso queda en el mensaje de sistema
 * (provider_message_id único), así un reintento de Sol2 no duplica nada. Los documentos llegan después, uno por uno.
 */
final class ExternalWhatsappHandoffReceiver
{
    public const SOURCE = 'sol2';

    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const MARKER_PREFIX = 'sol2-handoff:';

    private const FILE_PREFIX = 'sol2-file:';

    private const MEDIA_DIRECTORY = 'whatsapp-agent/media';

    /**
     * @var array<string, array{extension: string, type: WhatsappMessageType}>
     */
    private const ALLOWED_FILES = [
        'image/jpeg' => ['extension' => 'jpg', 'type' => WhatsappMessageType::Image],
        'image/png' => ['extension' => 'png', 'type' => WhatsappMessageType::Image],
        'image/webp' => ['extension' => 'webp', 'type' => WhatsappMessageType::Image],
        'application/pdf' => ['extension' => 'pdf', 'type' => WhatsappMessageType::Document],
    ];

    public function __construct(private readonly WhatsappAnalystNotifier $notifier) {}

    /**
     * @param  array{reference: string, phone: string, name?: string|null, document_number?: string|null, reason?: string|null, summary?: string|null, line?: string|null, origin?: string|null, referred_by?: string|null}  $data
     * @return array{conversation: WhatsappConversation, created: bool}
     */
    public function receive(array $data, ApiClient $client): array
    {
        $phone = WhatsappPhoneNumber::normalize($data['phone']);

        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'El teléfono del cliente no es válido.']);
        }

        $marker = self::MARKER_PREFIX.$data['reference'];
        $existing = $this->conversationForMarker($marker);

        if ($existing instanceof WhatsappConversation) {
            return ['conversation' => $existing, 'created' => false];
        }

        try {
            $conversation = DB::transaction(fn (): WhatsappConversation => $this->createHandoff($data, $phone, $marker));
        } catch (QueryException $exception) {
            $raced = $this->conversationForMarker($marker);

            if ($raced instanceof WhatsappConversation) {
                return ['conversation' => $raced, 'created' => false];
            }

            throw $exception;
        }

        AuditLogger::record(
            'whatsapp_conversation_sol2_handoff',
            'WhatsApp · Caso derivado desde '.(self::fromIntegracorp($data) ? 'IntegraCorp' : 'Sol2').' ('.$data['reference'].')',
            WhatsappConversation::class,
            $conversation->getKey(),
            $conversation->contact?->displayName(),
            ['module' => 'whatsapp_agent', 'reference' => $data['reference'], 'api_client_id' => $client->getKey(), 'origin' => self::fromIntegracorp($data) ? 'integracorp' : 'sol2', 'referred_by' => $data['referred_by'] ?? null],
        );

        WhatsappConversationEventLogger::record(
            $conversation->getKey(),
            WhatsappConversationEventType::Escalated,
            null,
            self::SOURCE,
            reason: $conversation->escalation_reason,
            meta: ['reference' => $data['reference'], 'off_hours' => (bool) $conversation->escalated_off_hours, 'origin' => self::fromIntegracorp($data) ? 'integracorp' : 'sol2', 'referred_by' => $data['referred_by'] ?? null],
            dedupeKey: 'escalated:'.$conversation->getKey().':sol2:'.$data['reference'],
        );

        if (! $conversation->escalated_off_hours) {
            $this->notifier->conversationEscalated($conversation);
        }

        return ['conversation' => $conversation, 'created' => true];
    }

    /**
     * @param  array{message_id: string, mime_type?: string|null, file_name?: string|null, caption?: string|null, content_base64: string}  $data
     * @return array{message: WhatsappMessage, created: bool}|null Null si la referencia no existe.
     */
    public function attachFile(string $reference, array $data): ?array
    {
        $conversation = $this->conversationForMarker(self::MARKER_PREFIX.$reference);

        if (! $conversation instanceof WhatsappConversation) {
            return null;
        }

        $providerId = mb_substr(self::FILE_PREFIX.$data['message_id'], 0, 191);
        $existing = WhatsappMessage::query()->where('provider_message_id', $providerId)->first();

        if ($existing instanceof WhatsappMessage) {
            return ['message' => $existing, 'created' => false];
        }

        $contents = base64_decode(preg_replace('/^data:[^,]*,/', '', trim($data['content_base64'])) ?? '', true);

        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages(['content_base64' => 'El contenido del archivo no es un base64 válido.']);
        }

        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw ValidationException::withMessages(['content_base64' => 'El archivo pasa del tamaño permitido.']);
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $allowed = self::ALLOWED_FILES[$mime] ?? null;

        if ($allowed === null) {
            throw ValidationException::withMessages(['content_base64' => 'Tipo de archivo no permitido ('.$mime.'). Solo imágenes JPG, PNG, WEBP o PDF.']);
        }

        $path = self::MEDIA_DIRECTORY.'/'.now()->format('Y/m').'/sol2-'.Str::random(24).'.'.$allowed['extension'];
        Storage::disk(WhatsappMessage::MEDIA_DISK)->put($path, $contents);

        try {
            $message = WhatsappMessage::query()->create([
                'whatsapp_conversation_id' => $conversation->getKey(),
                'author' => WhatsappMessageAuthor::Customer,
                'type' => $allowed['type'],
                'body' => filled($data['caption'] ?? null) ? mb_substr(trim((string) $data['caption']), 0, 1000) : null,
                'provider_message_id' => $providerId,
                'media_path' => $path,
                'media_mime' => $mime,
                'meta' => array_filter([
                    'provider' => self::SOURCE,
                    'source' => 'Enviado a Sol2 antes de la derivación',
                    'file_name' => filled($data['file_name'] ?? null) ? mb_substr(basename((string) $data['file_name']), 0, 150) : null,
                ]),
            ]);
        } catch (Throwable $exception) {
            Storage::disk(WhatsappMessage::MEDIA_DISK)->delete($path);

            $raced = WhatsappMessage::query()->where('provider_message_id', $providerId)->first();

            if ($raced instanceof WhatsappMessage) {
                return ['message' => $raced, 'created' => false];
            }

            throw $exception;
        }

        app(WhatsappCustomerRecords::class)->fileSol2Attachment($message);

        return ['message' => $message, 'created' => true];
    }

    /**
     * @param  array{reference: string, phone: string, name?: string|null, document_number?: string|null, reason?: string|null, summary?: string|null, line?: string|null, origin?: string|null, referred_by?: string|null}  $data
     */
    private function createHandoff(array $data, string $phone, string $marker): WhatsappConversation
    {
        $contact = WhatsappContact::query()->lockForUpdate()->firstOrNew(['phone' => $phone]);
        $name = filled($data['name'] ?? null) ? mb_substr(trim((string) $data['name']), 0, 160) : null;
        $document = filled($data['document_number'] ?? null) ? (string) $data['document_number'] : null;

        if ($name !== null && blank($contact->full_name)) {
            $contact->full_name = $name;
        }

        if ($document !== null && blank($contact->document_number)) {
            $contact->document_type = 'V';
            $contact->document_number = $document;
        }

        $contact->last_message_at ??= now();
        $contact->save();

        $conversation = WhatsappConversation::query()
            ->where('whatsapp_contact_id', $contact->getKey())
            ->open()
            ->latest('id')
            ->lockForUpdate()
            ->first();

        $withinHours = WhatsappAnalystSchedule::current()->isWithinHours();
        $reason = filled($data['reason'] ?? null)
            ? mb_substr(trim((string) $data['reason']), 0, 500)
            : 'Derivado desde Sol2 (Tu Dr. En Casa): Gestión de medicamentos';
        $summary = filled($data['summary'] ?? null) ? trim((string) $data['summary']) : null;

        if (! $conversation instanceof WhatsappConversation) {
            $conversation = new WhatsappConversation(['whatsapp_contact_id' => $contact->getKey()]);
            $conversation->state = ['stage' => 'enviado_analista'];
        }

        $alreadyWithAnalyst = $conversation->exists && $conversation->status === WhatsappConversationStatus::InProgress;

        $conversation->forceFill([
            'handled_by' => WhatsappConversationHandler::Analyst,
            'assigned_user_id' => $alreadyWithAnalyst ? $conversation->assigned_user_id : null,
            'status' => $alreadyWithAnalyst
                ? WhatsappConversationStatus::InProgress
                : ($withinHours ? WhatsappConversationStatus::NeedsAnalyst : WhatsappConversationStatus::PendingNextShift),
            'escalation_reason' => $reason,
            'summary' => $summary ?? $conversation->summary,
            'escalated_at' => $alreadyWithAnalyst ? $conversation->escalated_at : now(),
            'escalated_off_hours' => $alreadyWithAnalyst ? (bool) $conversation->escalated_off_hours : ! $withinHours,
            'state' => [
                ...($conversation->state ?? []),
                'stage' => 'enviado_analista',
                WhatsappConversation::AGENT_LOCK_KEY => self::SOURCE,
                'sol2_reference' => $data['reference'],
                'sol_line' => filled($data['line'] ?? null) ? mb_strtolower((string) $data['line']) : (($conversation->state ?? [])['sol_line'] ?? null),
                'derived_from' => self::fromIntegracorp($data) ? 'integracorp' : 'sol2',
                'derived_by' => self::fromIntegracorp($data) && filled($data['referred_by'] ?? null) ? mb_substr(trim((string) $data['referred_by']), 0, 120) : null,
            ],
        ])->save();

        WhatsappMessage::query()->create([
            'whatsapp_conversation_id' => $conversation->getKey(),
            'author' => WhatsappMessageAuthor::System,
            'type' => WhatsappMessageType::Text,
            'provider_message_id' => $marker,
            'body' => $this->note($data, $name, $document, $summary),
            'meta' => ['provider' => self::SOURCE, 'reference' => $data['reference']],
        ]);

        return $conversation->refresh()->load('contact');
    }

    /**
     * @param  array{reference: string}  $data
     */
    /**
     * El caso lo derivó un analista de IntegraCorp (no el bot con la opción 2).
     *
     * @param  array<string, mixed>  $data
     */
    private static function fromIntegracorp(array $data): bool
    {
        return ($data['origin'] ?? null) === 'integracorp';
    }

    private function note(array $data, ?string $name, ?string $document, ?string $summary): string
    {
        $from = self::fromIntegracorp($data)
            ? 'Caso derivado desde IntegraCorp'.(filled($data['referred_by'] ?? null) ? ' por '.mb_substr(trim((string) $data['referred_by']), 0, 120) : '').' · Tu Dr. En Casa. Ref. '.$data['reference'].'.'
            : 'Caso derivado desde Sol2 · Tu Dr. En Casa (Gestión de medicamentos). Ref. '.$data['reference'].'.';
        $lines = [
            $from,
            'Lo atiende solo un analista: escríbale al cliente desde aquí; el asistente no responde en esta conversación.',
            'Nombre: '.($name ?? '—').' · Cédula: '.($document ?? '—'),
        ];

        if ($summary !== null) {
            $lines[] = mb_substr($summary, 0, 3000);
        }

        return implode("\n", $lines);
    }

    private function conversationForMarker(string $marker): ?WhatsappConversation
    {
        $conversationId = WhatsappMessage::query()->where('provider_message_id', $marker)->value('whatsapp_conversation_id');

        return $conversationId !== null ? WhatsappConversation::query()->with('contact')->find($conversationId) : null;
    }
}
