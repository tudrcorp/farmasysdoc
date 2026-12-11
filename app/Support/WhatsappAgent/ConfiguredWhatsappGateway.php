<?php

namespace App\Support\WhatsappAgent;

use App\Models\WhatsappAgentSetting;

/**
 * El canal que eligió el administrador en «Asistente WhatsApp» (Ultramsg o Evolution API).
 * Se decide en cada envío, así el cambio de proveedor aplica al instante, también en los workers de cola.
 *
 * Los archivos se descargan por donde llegaron, aunque luego se haya cambiado de proveedor.
 */
final class ConfiguredWhatsappGateway implements WhatsappGateway
{
    public function __construct(
        private readonly UltramsgWhatsappGateway $ultramsg,
        private readonly EvolutionWhatsappGateway $evolution,
    ) {}

    public function isConfigured(): bool
    {
        return $this->active()->isConfigured();
    }

    public function sendText(string $phone, string $body): WhatsappSendResult
    {
        return $this->active()->sendText($phone, $body);
    }

    public function sendImage(string $phone, string $contents, ?string $caption = null): WhatsappSendResult
    {
        return $this->active()->sendImage($phone, $contents, $caption);
    }

    public function sendDocument(string $phone, string $contents, string $filename, ?string $caption = null): WhatsappSendResult
    {
        return $this->active()->sendDocument($phone, $contents, $filename, $caption);
    }

    public function markChatRead(string $phone): bool
    {
        return $this->active()->markChatRead($phone);
    }

    public function sendTyping(string $phone, int $seconds): void
    {
        $this->active()->sendTyping($phone, $seconds);
    }

    public function downloadMedia(string $url): ?array
    {
        return str_starts_with($url, EvolutionInboundMessage::MEDIA_URL_PREFIX)
            ? $this->evolution->downloadMedia($url)
            : $this->ultramsg->downloadMedia($url);
    }

    private function active(): WhatsappGateway
    {
        return WhatsappAgentSetting::current()->usesEvolution() ? $this->evolution : $this->ultramsg;
    }
}
