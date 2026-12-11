<?php

namespace App\Support\WhatsappAgent;

use App\Enums\WhatsappMessageType;

/**
 * Mensaje entrante del cliente, ya interpretado y sin nada propio del proveedor.
 * Lo arman {@see UltramsgInboundMessage} y {@see EvolutionInboundMessage}.
 */
final readonly class WhatsappInboundMessage
{
    /**
     * @param  array<string, mixed>  $meta  Datos extra que se guardan con el mensaje (tipo del proveedor, referencia del archivo…).
     */
    public function __construct(
        public string $providerMessageId,
        public string $phone,
        public ?string $profileName,
        public WhatsappMessageType $type,
        public ?string $body,
        public ?string $mediaUrl,
        public ?float $latitude,
        public ?float $longitude,
        public ?string $quotedBody,
        public array $meta = [],
        public ?string $chatJid = null,
    ) {}
}
