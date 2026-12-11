<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappImageKind;
use App\Enums\WhatsappMessageAuthor;
use App\Enums\WhatsappMessageType;
use App\Models\PrescriptionReading;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Support\WhatsappAgent\PagoMovilFormat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Teléfono desde el que el cliente hizo el pago móvil, para que el analista no tenga que pedirlo.
 *
 * Cuando el chat lo atiende un analista y llega un comprobante de pago sin ese teléfono, se le pide
 * al cliente en el momento; su respuesta («04121234567», «el mismo»…) queda en el pago móvil de la
 * conversación y aparece ya escrita en «Conciliar pago móvil». Con el asistente al mando no hace nada:
 * su instrucción ya incluye pedirlo.
 */
final class WhatsappPagoMovilPayerPhone
{
    /** No se repite la pregunta antes de este tiempo, aunque lleguen varias capturas seguidas. */
    public const ASK_AGAIN_AFTER_MINUTES = 10;

    /** La respuesta del cliente se toma como el teléfono del pago durante este tiempo desde la pregunta. */
    public const ANSWER_WINDOW_HOURS = 24;

    public const QUESTION = 'Recibimos su comprobante de pago. Para verificarlo con el banco, ¿nos indica el número de teléfono desde el que hizo el Pago Móvil? Si fue desde este mismo número de WhatsApp, responda «el mismo».';

    public function __construct(private readonly WhatsappOutboundMessenger $messenger) {}

    /**
     * Llegó un comprobante de pago: guarda el teléfono si se lee en la captura o se lo pide al cliente.
     */
    public function afterProof(WhatsappConversation $conversation, PrescriptionReading $reading): void
    {
        if ($reading->image_kind !== WhatsappImageKind::PaymentProof || ! $this->applies($conversation)) {
            return;
        }

        $state = $conversation->pago_movil ?? [];

        if (filled($state['payer_phone'] ?? null)) {
            return;
        }

        $fromProof = PagoMovilFormat::phone(is_array($reading->payment_data) ? ($reading->payment_data['origin_phone'] ?? null) : null);

        if ($fromProof !== null) {
            $this->remember($conversation, $fromProof, 'la captura');

            return;
        }

        $askedAt = $this->askedAt($state);

        if ($askedAt !== null && $askedAt->greaterThan(now()->subMinutes(self::ASK_AGAIN_AFTER_MINUTES))) {
            return;
        }

        try {
            $this->messenger->queue($conversation->loadMissing('contact'), self::QUESTION, WhatsappMessageAuthor::Agent);
        } catch (Throwable $exception) {
            Log::warning('Asistente WhatsApp: no se pudo pedir el teléfono del pago móvil', ['conversation_id' => $conversation->getKey(), 'error' => $exception->getMessage()]);

            return;
        }

        $conversation->forceFill(['pago_movil' => [...$state, 'payer_phone_requested_at' => now()->toIso8601String()]])->save();
    }

    /**
     * El cliente escribió después de que se le pidió el teléfono: si trae uno válido (o «el mismo»), se guarda.
     */
    public function captureReply(WhatsappConversation $conversation, WhatsappMessage $message): void
    {
        if ($message->author !== WhatsappMessageAuthor::Customer || $message->type !== WhatsappMessageType::Text || ! $this->applies($conversation)) {
            return;
        }

        $state = $conversation->pago_movil ?? [];
        $askedAt = $this->askedAt($state);

        if (filled($state['payer_phone'] ?? null) || $askedAt === null || $askedAt->lessThan(now()->subHours(self::ANSWER_WINDOW_HOURS))) {
            return;
        }

        $phone = self::phoneFromText((string) $message->body, (string) $conversation->contact?->phone);

        if ($phone !== null) {
            $this->remember($conversation, $phone, 'el cliente');
        }
    }

    /**
     * «0412-123.45.67», «+58 412 1234567», «mi número es 04241234567» → 04121234567. «El mismo» → el número del chat.
     */
    public static function phoneFromText(string $text, string $chatPhone = ''): ?string
    {
        if (preg_match_all('/(?:\+?\s*58|0)?[\s.\-()]*4\d{2}[\s.\-()]*\d{3}[\s.\-]*\d{2}[\s.\-]*\d{2}/u', $text, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                $phone = PagoMovilFormat::phone($candidate);

                if ($phone !== null) {
                    return $phone;
                }
            }
        }

        $plain = mb_strtolower(trim($text));

        if ($chatPhone !== '' && preg_match('/\b(el\s+mismo|este\s+mismo|mismo\s+n[uú]mero|este\s+n[uú]mero|de\s+este|desde\s+este|el\s+de\s+aqu[ií])\b/u', $plain) === 1) {
            return PagoMovilFormat::phone($chatPhone);
        }

        return null;
    }

    private function applies(WhatsappConversation $conversation): bool
    {
        return $conversation->isOpen()
            && ! $conversation->isHandledByAgent()
            && (($conversation->pago_movil['status'] ?? null) !== WhatsappPagoMovilService::STATUS_CONCILIATED);
    }

    private function remember(WhatsappConversation $conversation, string $phone, string $source): void
    {
        $conversation->forceFill(['pago_movil' => [...($conversation->pago_movil ?? []), 'payer_phone' => $phone]])->save();

        WhatsappMessage::query()->create([
            'whatsapp_conversation_id' => $conversation->getKey(),
            'author' => WhatsappMessageAuthor::System,
            'type' => WhatsappMessageType::Text,
            'body' => 'Teléfono del pago móvil ('.$source.'): '.PagoMovilFormat::phoneForDisplay($phone),
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function askedAt(array $state): ?Carbon
    {
        try {
            return filled($state['payer_phone_requested_at'] ?? null) ? Carbon::parse((string) $state['payer_phone_requested_at']) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
