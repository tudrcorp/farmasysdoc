<?php

namespace App\Support\WhatsappAgent;

use App\Enums\WhatsappMessageType;

/**
 * Interpreta el webhook de Evolution API (evento MESSAGES_UPSERT) y lo lleva a la forma común
 * {@see WhatsappInboundMessage}.
 *
 * Evolution no manda una URL del archivo: manda la referencia del mensaje. Se guarda como
 * «evolution-media:{id}» y {@see EvolutionWhatsappGateway::downloadMedia()} la cambia por el archivo.
 */
final class EvolutionInboundMessage
{
    public const MEDIA_URL_PREFIX = 'evolution-media:';

    /**
     * Mensajes de servicio que no escribió el cliente: reacciones, ediciones, borrados, encuestas…
     *
     * @var list<string>
     */
    private const IGNORED_KINDS = [
        'reactionMessage',
        'protocolMessage',
        'senderKeyDistributionMessage',
        'messageContextInfo',
        'pollUpdateMessage',
        'editedMessage',
        'keepInChatMessage',
        'pinInChatMessage',
    ];

    /**
     * @var array<string, WhatsappMessageType>
     */
    private const MEDIA_KINDS = [
        'imageMessage' => WhatsappMessageType::Image,
        'audioMessage' => WhatsappMessageType::Audio,
        'documentMessage' => WhatsappMessageType::Document,
    ];

    /**
     * Devuelve los mensajes del cliente que trae el webhook (puede traer varios o ninguno).
     *
     * @param  array<string, mixed>  $payload
     * @return list<WhatsappInboundMessage>
     */
    public static function fromWebhookPayload(array $payload): array
    {
        if (self::eventName($payload) !== 'messages.upsert') {
            return [];
        }

        $data = $payload['data'] ?? null;

        if (! is_array($data)) {
            return [];
        }

        $items = array_is_list($data) ? $data : (is_array($data['messages'] ?? null) ? $data['messages'] : [$data]);
        $messages = [];

        foreach ($items as $item) {
            $message = is_array($item) ? self::fromItem($item) : null;

            if ($message !== null && ! isset($messages[$message->providerMessageId])) {
                $messages[$message->providerMessageId] = $message;
            }
        }

        return array_values($messages);
    }

    /**
     * Avisos de entrega de NUESTROS mensajes (evento MESSAGES_UPDATE): llegó al teléfono (doble check gris)
     * o lo leyó (doble check azul; una nota de voz escuchada cuenta como leída). Por mensaje queda el
     * aviso más avanzado. Acepta las dos formas de Evolution: {keyId, fromMe, status: "READ"} y
     * {key: {id, fromMe}, update: {status: 4}}.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{id: string, status: string, at: string|null}>
     */
    public static function receiptsFromWebhookPayload(array $payload): array
    {
        if (self::eventName($payload) !== 'messages.update') {
            return [];
        }

        $data = $payload['data'] ?? null;

        if (! is_array($data)) {
            return [];
        }

        $items = array_is_list($data) ? $data : (is_array($data['messages'] ?? null) ? $data['messages'] : [$data]);
        $at = is_string($payload['date_time'] ?? null) && $payload['date_time'] !== '' ? $payload['date_time'] : null;
        $rank = [self::RECEIPT_DELIVERED => 1, self::RECEIPT_READ => 2];
        $best = [];

        foreach (array_slice($items, 0, 200) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $key = is_array($item['key'] ?? null) ? $item['key'] : [];
            $fromMe = $item['fromMe'] ?? $key['fromMe'] ?? null;

            if ($fromMe !== null && ! filter_var($fromMe, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $id = trim((string) ($item['keyId'] ?? $key['id'] ?? ''));

            if (preg_match('/^[A-Za-z0-9._:-]{6,191}$/', $id) !== 1) {
                continue;
            }

            $status = self::receiptStatus($item['status'] ?? ($item['update']['status'] ?? null));

            if ($status !== null && (! isset($best[$id]) || $rank[$status] > $rank[$best[$id]['status']])) {
                $best[$id] = ['id' => $id, 'status' => $status, 'at' => $at];
            }
        }

        return array_values($best);
    }

    public const RECEIPT_DELIVERED = 'delivered';

    public const RECEIPT_READ = 'read';

    private static function receiptStatus(mixed $raw): ?string
    {
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            return match ((int) $raw) {
                3 => self::RECEIPT_DELIVERED,
                4, 5 => self::RECEIPT_READ,
                default => null,
            };
        }

        return match (mb_strtoupper(trim((string) $raw))) {
            'DELIVERY_ACK' => self::RECEIPT_DELIVERED,
            'READ', 'PLAYED' => self::RECEIPT_READ,
            default => null,
        };
    }

    /**
     * «MESSAGES_UPSERT» o «messages.upsert», según cómo esté configurada la instancia.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function eventName(array $payload): string
    {
        return str_replace('_', '.', mb_strtolower(trim((string) ($payload['event'] ?? ''))));
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private static function fromItem(array $item): ?WhatsappInboundMessage
    {
        $key = is_array($item['key'] ?? null) ? $item['key'] : [];

        if (filter_var($key['fromMe'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $remoteJid = trim((string) ($key['remoteJid'] ?? ''));
        $providerId = trim((string) ($key['id'] ?? ''));

        if ($remoteJid === '' || $providerId === '' || self::isIgnoredChat($remoteJid)) {
            return null;
        }

        [$phone, $chatJid] = self::resolveSender($remoteJid, $key);

        if ($phone === null) {
            return null;
        }

        $content = self::unwrap($item['message'] ?? null);
        $kind = self::kind((string) ($item['messageType'] ?? ''), $content);

        if ($kind === '' || in_array($kind, self::IGNORED_KINDS, true)) {
            return null;
        }

        $part = is_array($content[$kind] ?? null) ? $content[$kind] : [];
        $type = self::MEDIA_KINDS[$kind] ?? match ($kind) {
            'conversation', 'extendedTextMessage', 'buttonsResponseMessage', 'templateButtonReplyMessage', 'listResponseMessage' => WhatsappMessageType::Text,
            'locationMessage', 'liveLocationMessage' => WhatsappMessageType::Location,
            default => WhatsappMessageType::Other,
        };

        $body = self::body($kind, $content, $part);

        if ($type === WhatsappMessageType::Text && $body === null) {
            return null;
        }

        [$latitude, $longitude] = $type === WhatsappMessageType::Location ? self::coordinates($part) : [null, null];
        $contextInfo = is_array($item['contextInfo'] ?? null) ? $item['contextInfo'] : (is_array($part['contextInfo'] ?? null) ? $part['contextInfo'] : []);
        $providerMessageId = mb_substr($providerId, 0, 191);

        return new WhatsappInboundMessage(
            providerMessageId: $providerMessageId,
            phone: $phone,
            profileName: self::profileName($item['pushName'] ?? null),
            type: $type,
            body: $body,
            mediaUrl: $type->hasMedia() ? self::MEDIA_URL_PREFIX.$providerMessageId : null,
            latitude: $latitude,
            longitude: $longitude,
            quotedBody: self::quotedBody($contextInfo),
            meta: array_filter([
                'provider' => 'evolution',
                'provider_type' => $kind,
                'remote_jid' => mb_substr($remoteJid, 0, 100),
                'file_name' => $type === WhatsappMessageType::Document ? self::clean($part['fileName'] ?? $part['title'] ?? null) : null,
                'media_mime' => $type->hasMedia() ? self::clean($part['mimetype'] ?? null) : null,
                'evolution_media' => $type->hasMedia() ? self::mediaReference($key, $remoteJid, $kind, $part) : null,
            ]),
            chatJid: $chatJid,
        );
    }

    /**
     * Teléfono del cliente y, si WhatsApp lo esconde detrás de un chat privado (…@lid), ese chat.
     * Evolution 2.3 ya suele poner el número real en remoteJidAlt / senderPn.
     *
     * @param  array<string, mixed>  $key
     * @return array{0: string|null, 1: string|null}
     */
    private static function resolveSender(string $remoteJid, array $key): array
    {
        if (! str_ends_with(mb_strtolower($remoteJid), '@lid')) {
            return [WhatsappPhoneNumber::normalize($remoteJid), null];
        }

        foreach ([$key['remoteJidAlt'] ?? null, $key['senderPn'] ?? null] as $alternative) {
            if (is_string($alternative) && str_contains($alternative, '@s.whatsapp.net')) {
                $phone = WhatsappPhoneNumber::normalize($alternative);

                if ($phone !== null) {
                    return [$phone, null];
                }
            }
        }

        $lidDigits = (string) preg_replace('/\D+/', '', (string) strstr($remoteJid, '@', true));

        if ($lidDigits === '' || strlen($lidDigits) > 20) {
            return [null, null];
        }

        return [$lidDigits, mb_substr($remoteJid, 0, 100)];
    }

    private static function isIgnoredChat(string $jid): bool
    {
        $jid = mb_strtolower($jid);

        return WhatsappPhoneNumber::isGroupChat($jid)
            || str_ends_with($jid, '@broadcast')
            || str_ends_with($jid, '@newsletter');
    }

    /**
     * Mensajes temporales, «ver una vez» y documentos con texto vienen envueltos.
     *
     * @return array<string, mixed>
     */
    private static function unwrap(mixed $message): array
    {
        $content = is_array($message) ? $message : [];

        for ($depth = 0; $depth < 4; $depth++) {
            $wrapper = null;

            foreach (['ephemeralMessage', 'viewOnceMessage', 'viewOnceMessageV2', 'viewOnceMessageV2Extension', 'documentWithCaptionMessage'] as $name) {
                if (is_array($content[$name]['message'] ?? null)) {
                    $wrapper = $content[$name]['message'];

                    break;
                }
            }

            if ($wrapper === null) {
                break;
            }

            $content = $wrapper;
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private static function kind(string $messageType, array $content): string
    {
        if ($messageType !== '' && $messageType !== 'unknown' && ($messageType === 'conversation' || array_key_exists($messageType, $content))) {
            return $messageType;
        }

        foreach (array_keys($content) as $name) {
            if (! in_array($name, ['messageContextInfo', 'base64'], true)) {
                return (string) $name;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $part
     */
    private static function body(string $kind, array $content, array $part): ?string
    {
        return match ($kind) {
            'conversation' => self::clean($content['conversation'] ?? null),
            'extendedTextMessage' => self::clean($part['text'] ?? null),
            'buttonsResponseMessage' => self::clean($part['selectedDisplayText'] ?? $part['selectedButtonId'] ?? null),
            'templateButtonReplyMessage' => self::clean($part['selectedDisplayText'] ?? $part['selectedId'] ?? null),
            'listResponseMessage' => self::clean($part['title'] ?? ($part['singleSelectReply']['selectedRowId'] ?? null)),
            'locationMessage', 'liveLocationMessage' => self::clean($part['address'] ?? $part['name'] ?? $part['caption'] ?? null),
            'contactMessage' => self::clean($part['displayName'] ?? null),
            default => self::clean($part['caption'] ?? null),
        };
    }

    /**
     * @param  array<string, mixed>  $part
     * @return array{0: float|null, 1: float|null}
     */
    private static function coordinates(array $part): array
    {
        $latitude = $part['degreesLatitude'] ?? null;
        $longitude = $part['degreesLongitude'] ?? null;

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            return [null, null];
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return [null, null];
        }

        return [$latitude, $longitude];
    }

    /**
     * @param  array<string, mixed>  $contextInfo
     */
    private static function quotedBody(array $contextInfo): ?string
    {
        $quoted = is_array($contextInfo['quotedMessage'] ?? null) ? self::unwrap($contextInfo['quotedMessage']) : [];

        if ($quoted === []) {
            return null;
        }

        $text = self::clean($quoted['conversation'] ?? null)
            ?? self::clean($quoted['extendedTextMessage']['text'] ?? null)
            ?? self::clean($quoted['imageMessage']['caption'] ?? null)
            ?? self::clean($quoted['documentMessage']['caption'] ?? null);

        return $text !== null ? mb_substr($text, 0, 1000) : null;
    }

    /**
     * Lo que pide /chat/getBase64FromMediaMessage para descargar el archivo: la clave y el mensaje
     * tal como llegaron, sin la miniatura (pesa y no hace falta).
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $part
     * @return array<string, mixed>
     */
    private static function mediaReference(array $key, string $remoteJid, string $kind, array $part): array
    {
        unset($part['jpegThumbnail'], $part['contextInfo'], $part['waveform'], $part['thumbnailDirectPath'], $part['thumbnailSha256'], $part['thumbnailEncSha256']);

        return [
            'key' => ['id' => (string) $key['id'], 'remoteJid' => $remoteJid, 'fromMe' => false],
            'message' => [$kind => $part],
        ];
    }

    private static function profileName(mixed $value): ?string
    {
        $name = self::clean($value);

        return $name === null || in_array($name, ['Você', 'You'], true) ? null : $name;
    }

    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
