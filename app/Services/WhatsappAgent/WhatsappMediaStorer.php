<?php

namespace App\Services\WhatsappAgent;

use App\Models\WhatsappMessage;
use App\Support\WhatsappAgent\WhatsappGateway;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Copia en disco privado la foto o nota de voz del cliente (las URLs del proveedor caducan).
 * Son datos de salud: nunca se guardan en el disco público.
 */
final class WhatsappMediaStorer
{
    private const DIRECTORY = 'whatsapp-agent/media';

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'audio/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'application/pdf' => 'pdf',
        'image/heic' => 'heic',
        'audio/amr' => 'amr',
    ];

    public function __construct(private readonly WhatsappGateway $gateway) {}

    public function store(WhatsappMessage $message): bool
    {
        if ($message->hasStoredMedia()) {
            return true;
        }

        if (blank($message->media_url)) {
            return false;
        }

        $download = $this->gateway->downloadMedia((string) $message->media_url);

        if ($download === null) {
            return false;
        }

        $mime = $download['mime'] ?? null;
        $extension = self::EXTENSIONS[(string) $mime] ?? $this->extensionFromName($message);
        $path = self::DIRECTORY.'/'.now()->format('Y/m').'/'.$message->getKey().'-'.Str::random(12).'.'.Str::lower($extension);

        Storage::disk(WhatsappMessage::MEDIA_DISK)->put($path, $download['contents']);

        $message->forceFill([
            'media_path' => $path,
            'media_mime' => $mime,
        ])->save();

        return true;
    }

    /**
     * Sin tipo conocido: la extensión del nombre que mandó el cliente o la de la URL del proveedor.
     */
    private function extensionFromName(WhatsappMessage $message): string
    {
        $fileName = is_string($message->meta['file_name'] ?? null) ? $message->meta['file_name'] : null;

        foreach ([$fileName, (string) parse_url((string) $message->media_url, PHP_URL_PATH)] as $candidate) {
            $extension = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(pathinfo((string) $candidate, PATHINFO_EXTENSION)));

            if ($extension !== '' && strlen($extension) <= 5) {
                return $extension;
            }
        }

        return 'bin';
    }
}
