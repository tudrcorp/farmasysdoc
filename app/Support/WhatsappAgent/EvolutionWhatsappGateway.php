<?php

namespace App\Support\WhatsappAgent;

use App\Enums\WhatsappMessageAuthor;
use App\Models\WhatsappContact;
use App\Models\WhatsappMessage;
use finfo;
use Illuminate\Support\Collection;

/**
 * Envío y descarga por Evolution API con la instancia configurada en «Asistente WhatsApp».
 */
final class EvolutionWhatsappGateway implements WhatsappGateway
{
    private const MAX_MEDIA_BYTES = 16 * 1024 * 1024;

    private const READ_RECEIPT_MESSAGES = 10;

    public function isConfigured(): bool
    {
        return EvolutionApi::fromSettings()->isConfigured();
    }

    public function sendText(string $phone, string $body): WhatsappSendResult
    {
        $text = trim($body);

        if ($text === '') {
            return WhatsappSendResult::failed('El mensaje está vacío.');
        }

        return $this->send('message/sendText', $phone, [
            'text' => mb_substr($text, 0, 4096),
            'linkPreview' => false,
        ], 20);
    }

    public function sendImage(string $phone, string $contents, ?string $caption = null): WhatsappSendResult
    {
        return $this->sendMedia($phone, 'image', $contents, 'imagen.'.$this->extensionFor($contents, 'jpg'), $caption);
    }

    public function sendDocument(string $phone, string $contents, string $filename, ?string $caption = null): WhatsappSendResult
    {
        return $this->sendMedia($phone, 'document', $contents, $filename, $caption);
    }

    /**
     * Evolution mantiene «escribiendo…» durante `delay` y responde recién al terminar: no se espera esa respuesta.
     */
    public function sendTyping(string $phone, int $seconds): void
    {
        $api = EvolutionApi::fromSettings();
        $contact = $this->contactFor($phone);
        $number = $contact instanceof WhatsappContact ? $this->chatJidFor($contact) : $this->recipient($phone);

        if (! $api->isConfigured() || $number === null || $seconds <= 0) {
            return;
        }

        $api->fireAndForget($api->instancePath('chat/sendPresence'), [
            'number' => $number,
            'presence' => 'composing',
            'delay' => min(25, $seconds) * 1000,
        ]);
    }

    /**
     * Evolution marca como leídos mensajes concretos: se marcan los últimos del cliente.
     */
    public function markChatRead(string $phone): bool
    {
        $api = EvolutionApi::fromSettings();
        $contact = $this->contactFor($phone);

        if (! $api->isConfigured() || ! $contact instanceof WhatsappContact) {
            return false;
        }

        $messages = $this->latestCustomerMessages($contact, self::READ_RECEIPT_MESSAGES);

        if ($messages->isEmpty()) {
            return false;
        }

        $fallbackJid = $this->chatJidFor($contact, $messages);

        return $api->post($api->instancePath('chat/markMessageAsRead'), [
            'readMessages' => $messages->map(fn (WhatsappMessage $message): array => [
                'remoteJid' => self::remoteJidOf($message) ?? $fallbackJid,
                'fromMe' => false,
                'id' => (string) $message->provider_message_id,
            ])->values()->all(),
        ], 8)['ok'];
    }

    /**
     * Chat por el que escribe el cliente. WhatsApp puede llevar la conversación por un chat privado (…@lid)
     * aunque se conozca el número: «escribiendo…» y los vistos solo aparecen si se mandan a ese chat.
     * Orden: el chat del último mensaje del cliente, el chat privado guardado y, por último, el número.
     *
     * @param  Collection<int, WhatsappMessage>|null  $messages
     */
    private function chatJidFor(WhatsappContact $contact, ?Collection $messages = null): string
    {
        foreach ($messages ?? $this->latestCustomerMessages($contact, 5) as $message) {
            $jid = self::remoteJidOf($message);

            if ($jid !== null) {
                return $jid;
            }
        }

        return filled($contact->chat_jid) ? (string) $contact->chat_jid : $contact->phone.'@s.whatsapp.net';
    }

    /**
     * @return Collection<int, WhatsappMessage>
     */
    private function latestCustomerMessages(WhatsappContact $contact, int $limit): Collection
    {
        return WhatsappMessage::query()
            ->whereHas('conversation', fn ($query) => $query->where('whatsapp_contact_id', $contact->getKey()))
            ->where('author', WhatsappMessageAuthor::Customer)
            ->whereNotNull('provider_message_id')
            ->where('provider_message_id', 'not like', 'sol2-%')
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'provider_message_id', 'meta']);
    }

    /**
     * Chat de WhatsApp de donde llegó el mensaje (lo guarda {@see EvolutionInboundMessage}).
     */
    private static function remoteJidOf(WhatsappMessage $message): ?string
    {
        $jid = is_array($message->meta) ? ($message->meta['remote_jid'] ?? $message->meta['evolution_media']['key']['remoteJid'] ?? null) : null;

        return is_string($jid) && preg_match('/^[0-9]{5,20}@(lid|s\.whatsapp\.net)$/', $jid) === 1 ? $jid : null;
    }

    /**
     * Recibe «evolution-media:{id}» (lo que guarda {@see EvolutionInboundMessage}) y pide el archivo
     * a Evolution con la referencia original del mensaje.
     */
    public function downloadMedia(string $url): ?array
    {
        if (! str_starts_with($url, EvolutionInboundMessage::MEDIA_URL_PREFIX)) {
            return null;
        }

        $providerId = substr($url, strlen(EvolutionInboundMessage::MEDIA_URL_PREFIX));
        $api = EvolutionApi::fromSettings();

        if ($providerId === '' || ! $api->isConfigured()) {
            return null;
        }

        $message = WhatsappMessage::query()->where('provider_message_id', $providerId)->first();
        $reference = $message?->meta['evolution_media'] ?? null;

        if (! is_array($reference) || ! is_array($reference['key'] ?? null)) {
            $reference = ['key' => ['id' => $providerId]];
        }

        $result = $api->post($api->instancePath('chat/getBase64FromMediaMessage'), [
            'message' => $reference,
            'convertToMp4' => false,
        ], 60);

        $encoded = $result['ok'] ? (string) ($result['body']['base64'] ?? '') : '';

        if ($encoded === '' || strlen($encoded) > (int) ceil(self::MAX_MEDIA_BYTES * 4 / 3) + 16) {
            return null;
        }

        $contents = base64_decode((string) preg_replace('/^data:[^,]*,/', '', $encoded), true);

        if ($contents === false || $contents === '' || strlen($contents) > self::MAX_MEDIA_BYTES) {
            return null;
        }

        $mime = $result['body']['mimetype'] ?? ($message?->meta['media_mime'] ?? null);

        return [
            'contents' => $contents,
            'mime' => is_string($mime) && $mime !== '' ? mb_strtolower(trim(explode(';', $mime)[0])) : $this->detectMime($contents),
        ];
    }

    private function sendMedia(string $phone, string $mediaType, string $contents, string $filename, ?string $caption): WhatsappSendResult
    {
        if ($contents === '') {
            return WhatsappSendResult::failed('El archivo está vacío.');
        }

        if (strlen($contents) > self::MAX_MEDIA_BYTES) {
            return WhatsappSendResult::failed('El archivo pesa más de 16 MB.');
        }

        return $this->send('message/sendMedia', $phone, array_filter([
            'mediatype' => $mediaType,
            'mimetype' => $this->detectMime($contents) ?? 'application/octet-stream',
            'media' => base64_encode($contents),
            'fileName' => mb_substr($filename, 0, 120),
            'caption' => filled($caption) ? mb_substr((string) $caption, 0, 1024) : null,
        ]), 60);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(string $path, string $phone, array $payload, int $timeout): WhatsappSendResult
    {
        $api = EvolutionApi::fromSettings();

        if (! $api->isConfigured()) {
            return WhatsappSendResult::failed('La instancia de Evolution del asistente no está configurada.');
        }

        $number = $this->recipient($phone);

        if ($number === null) {
            return WhatsappSendResult::failed('Número de teléfono inválido.');
        }

        $result = $api->post($api->instancePath($path), ['number' => $number, ...$payload], $timeout);

        if (! $result['ok']) {
            return WhatsappSendResult::failed((string) $result['error']);
        }

        $id = $result['body']['key']['id'] ?? null;

        if (! is_string($id) || $id === '') {
            return WhatsappSendResult::failed('Evolution no confirmó el envío.');
        }

        return new WhatsappSendResult(true, $id);
    }

    /**
     * A quién se envía: el número, o el chat privado (…@lid) si WhatsApp no entregó el número del cliente.
     */
    private function recipient(string $phone): ?string
    {
        $normalized = WhatsappPhoneNumber::normalize($phone);

        if ($normalized === null) {
            return null;
        }

        $chatJid = $this->contactFor($normalized)?->chat_jid;

        return filled($chatJid) ? (string) $chatJid : $normalized;
    }

    private function contactFor(string $phone): ?WhatsappContact
    {
        $normalized = WhatsappPhoneNumber::normalize($phone);

        return $normalized === null ? null : WhatsappContact::query()->where('phone', $normalized)->first();
    }

    private function detectMime(string $contents): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        return is_string($mime) && $mime !== '' ? $mime : null;
    }

    private function extensionFor(string $contents, string $fallback): string
    {
        return match ($this->detectMime($contents)) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/jpeg' => 'jpg',
            default => $fallback,
        };
    }
}
