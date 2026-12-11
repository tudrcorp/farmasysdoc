<?php

namespace App\Support\WhatsappAgent;

use App\Models\WhatsappAgentSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Llamadas HTTP a Evolution API (v2.3) con la instancia configurada en «Asistente WhatsApp».
 * La clave global va en el encabezado «apikey» y nunca se escribe en el log.
 *
 * Es el mismo servidor de Evolution que usa IntegraCorp: cada número es una instancia distinta.
 */
final class EvolutionApi
{
    public const STATE_OPEN = 'open';

    public const STATE_CONNECTING = 'connecting';

    public const STATE_CLOSED = 'close';

    public const STATE_MISSING = 'missing';

    public const STATE_UNREACHABLE = 'unreachable';

    public const STATE_UNAUTHORIZED = 'unauthorized';

    /**
     * Eventos que la instancia le manda a Farmasysdoc: mensajes nuevos, entregado/leído (doble check)
     * y estado de la conexión.
     *
     * @var list<string>
     */
    public const WEBHOOK_EVENTS = ['MESSAGES_UPSERT', 'MESSAGES_UPDATE', 'CONNECTION_UPDATE'];

    public function __construct(private readonly WhatsappAgentSetting $setting) {}

    public static function fromSettings(): self
    {
        return new self(WhatsappAgentSetting::current());
    }

    public function isConfigured(): bool
    {
        return $this->setting->hasEvolutionCredentials();
    }

    public function instance(): string
    {
        return trim((string) $this->setting->evolution_instance);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, status: int, body: array<string, mixed>, error: string|null}
     */
    public function post(string $path, array $body, int $timeout = 20): array
    {
        return $this->request('post', $path, $body, $timeout);
    }

    /**
     * @return array{ok: bool, status: int, body: array<string, mixed>, error: string|null}
     */
    public function get(string $path, int $timeout = 10): array
    {
        return $this->request('get', $path, [], $timeout);
    }

    /**
     * Petición de mejor esfuerzo sin esperar la respuesta (p. ej. «escribiendo…», que Evolution responde al terminar).
     * No escribe en el log: el corte por tiempo es lo esperado.
     *
     * @param  array<string, mixed>  $body
     */
    public function fireAndForget(string $path, array $body): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        try {
            Http::withHeaders(['apikey' => (string) $this->setting->evolution_api_key])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(2)
                ->timeout(1)
                ->post($this->baseUrl().'/'.$path, $body);
        } catch (Throwable) {
        }
    }

    /**
     * Ruta con el nombre de la instancia al final: «message/sendText» → «message/sendText/farmadoc».
     */
    public function instancePath(string $path): string
    {
        return trim($path, '/').'/'.rawurlencode($this->instance());
    }

    /**
     * Estado del número: open (vinculado), connecting (esperando el QR), close, missing (no existe la instancia),
     * unreachable (Evolution no responde) o unauthorized (la clave no coincide).
     *
     * @return array{state: string, detail: string}
     */
    public function connectionState(): array
    {
        if (! $this->isConfigured()) {
            return ['state' => self::STATE_UNREACHABLE, 'detail' => 'Faltan la URL, la clave o la instancia de Evolution.'];
        }

        $result = $this->get($this->instancePath('instance/connectionState'));

        if ($result['status'] === 0) {
            return ['state' => self::STATE_UNREACHABLE, 'detail' => 'Evolution API no responde en '.$this->baseUrl().'.'];
        }

        if (in_array($result['status'], [401, 403], true)) {
            return ['state' => self::STATE_UNAUTHORIZED, 'detail' => 'La clave de Evolution no coincide.'];
        }

        if ($result['status'] === 404) {
            return ['state' => self::STATE_MISSING, 'detail' => 'La instancia «'.$this->instance().'» todavía no existe en Evolution.'];
        }

        $state = mb_strtolower((string) ($result['body']['instance']['state'] ?? $result['body']['state'] ?? ''));

        return match ($state) {
            self::STATE_OPEN => ['state' => self::STATE_OPEN, 'detail' => 'El número está vinculado y recibiendo mensajes.'],
            self::STATE_CONNECTING => ['state' => self::STATE_CONNECTING, 'detail' => 'La instancia espera que escaneen el código QR.'],
            self::STATE_CLOSED => ['state' => self::STATE_CLOSED, 'detail' => 'El número está desvinculado. Vuelva a escanear el código QR.'],
            default => ['state' => self::STATE_UNREACHABLE, 'detail' => 'Evolution respondió sin estado (código '.$result['status'].').'],
        };
    }

    /**
     * Crea la instancia si no existe. No toca una que ya existe (ni la desvincula).
     *
     * @return array{ok: bool, error: string|null}
     */
    public function ensureInstance(): array
    {
        $state = $this->connectionState();

        if ($state['state'] !== self::STATE_MISSING) {
            return in_array($state['state'], [self::STATE_UNREACHABLE, self::STATE_UNAUTHORIZED], true)
                ? ['ok' => false, 'error' => $state['detail']]
                : ['ok' => true, 'error' => null];
        }

        $result = $this->post('instance/create', [
            'instanceName' => $this->instance(),
            'integration' => 'WHATSAPP-BAILEYS',
            'qrcode' => true,
            'groupsIgnore' => true,
            'readMessages' => false,
            'alwaysOnline' => false,
            'syncFullHistory' => false,
        ], 30);

        return ['ok' => $result['ok'], 'error' => $result['ok'] ? null : 'No se pudo crear la instancia: '.$result['error']];
    }

    /**
     * Apunta el webhook de la instancia a Farmasysdoc (mensajes y estado de la conexión).
     *
     * @return array{ok: bool, error: string|null}
     */
    public function configureWebhook(string $url): array
    {
        $result = $this->post($this->instancePath('webhook/set'), [
            'webhook' => [
                'enabled' => true,
                'url' => $url,
                'byEvents' => false,
                'base64' => false,
                'events' => self::WEBHOOK_EVENTS,
            ],
        ]);

        return ['ok' => $result['ok'], 'error' => $result['ok'] ? null : 'No se pudo configurar el webhook: '.$result['error']];
    }

    /**
     * Código QR para vincular el número (PNG en data URI). Null si ya está vinculado o no se pudo generar.
     *
     * @return array{qr: string|null, pairing_code: string|null, error: string|null}
     */
    public function qrCode(): array
    {
        $result = $this->get($this->instancePath('instance/connect'), 30);

        if (! $result['ok']) {
            return ['qr' => null, 'pairing_code' => null, 'error' => 'No se pudo generar el código QR: '.$result['error']];
        }

        $qr = (string) ($result['body']['base64'] ?? '');

        if ($qr !== '' && ! str_starts_with($qr, 'data:image/')) {
            $qr = 'data:image/png;base64,'.$qr;
        }

        $pairing = $result['body']['pairingCode'] ?? null;

        return [
            'qr' => str_starts_with($qr, 'data:image/png;base64,') ? $qr : null,
            'pairing_code' => is_string($pairing) && $pairing !== '' ? $pairing : null,
            'error' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok: bool, status: int, body: array<string, mixed>, error: string|null}
     */
    private function request(string $method, string $path, array $body, int $timeout): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'Evolution API no está configurada en «Asistente WhatsApp».'];
        }

        try {
            $pending = Http::withHeaders(['apikey' => (string) $this->setting->evolution_api_key])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout($timeout);

            /** @var Response $response */
            $response = $method === 'get'
                ? $pending->get($this->baseUrl().'/'.$path)
                : $pending->asJson()->post($this->baseUrl().'/'.$path, $body);
        } catch (Throwable $exception) {
            Log::warning('Asistente WhatsApp: error de conexión con Evolution', ['path' => $this->safePath($path), 'error' => $exception->getMessage()]);

            return ['ok' => false, 'status' => 0, 'body' => [], 'error' => 'No se pudo conectar con Evolution API.'];
        }

        $json = $response->json();
        $json = is_array($json) ? $json : [];

        if ($response->successful()) {
            return ['ok' => true, 'status' => $response->status(), 'body' => $json, 'error' => null];
        }

        $error = self::errorText($json) ?? 'Evolution respondió con el código '.$response->status().'.';

        Log::warning('Asistente WhatsApp: Evolution respondió con error', [
            'path' => $this->safePath($path),
            'status' => $response->status(),
            'error' => mb_substr($error, 0, 300),
        ]);

        return ['ok' => false, 'status' => $response->status(), 'body' => $json, 'error' => mb_substr($error, 0, 255)];
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) $this->setting->evolution_url), '/');
    }

    private function safePath(string $path): string
    {
        return mb_substr($path, 0, 120);
    }

    /**
     * Evolution responde los errores como {response: {message: [...]}} o {message: "..."}.
     * Un número que no tiene WhatsApp llega como [{exists: false, number: "..."}].
     *
     * @param  array<string, mixed>  $json
     */
    private static function errorText(array $json): ?string
    {
        $message = $json['response']['message'] ?? $json['message'] ?? $json['error'] ?? null;

        if (is_array($message)) {
            $first = $message[0] ?? null;

            if (is_array($first) && array_key_exists('exists', $first) && ! filter_var($first['exists'], FILTER_VALIDATE_BOOLEAN)) {
                return 'El número '.($first['number'] ?? '').' no tiene WhatsApp.';
            }

            $parts = array_map(fn (mixed $part): string => is_string($part) ? $part : (string) json_encode($part), $message);

            return trim(implode(' · ', $parts)) ?: null;
        }

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }
}
