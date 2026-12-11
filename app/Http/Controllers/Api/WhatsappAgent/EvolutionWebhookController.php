<?php

namespace App\Http\Controllers\Api\WhatsappAgent;

use App\Http\Controllers\Controller;
use App\Models\WhatsappAgentSetting;
use App\Services\WhatsappAgent\WhatsappDeliveryReceiptRecorder;
use App\Services\WhatsappAgent\WhatsappInboundMessageRecorder;
use App\Support\WhatsappAgent\EvolutionApi;
use App\Support\WhatsappAgent\EvolutionInboundMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Recibe los eventos de la instancia de Evolution API del asistente. La URL lleva el mismo secreto
 * que la de Ultramsg y solo se aceptan eventos de la instancia configurada (el servidor de Evolution
 * es compartido con IntegraCorp). Siempre responde rápido: el turno del asistente corre en la cola.
 * También recibe los avisos de entregado y leído de nuestros mensajes (doble check).
 */
class EvolutionWebhookController extends Controller
{
    public function __invoke(Request $request, string $secret, WhatsappInboundMessageRecorder $recorder, WhatsappDeliveryReceiptRecorder $receipts): JsonResponse
    {
        $setting = WhatsappAgentSetting::current();

        if (! hash_equals((string) $setting->webhook_secret, $secret)) {
            return response()->json(['message' => 'No autorizado.'], Response::HTTP_NOT_FOUND);
        }

        $payload = $request->all();
        $instance = trim((string) ($payload['instance'] ?? ''));

        if (! $setting->usesEvolution() || $instance === '' || ! hash_equals(trim((string) $setting->evolution_instance), $instance)) {
            return response()->json(['status' => 'ignored']);
        }

        $event = EvolutionInboundMessage::eventName($payload);

        if ($event === 'messages.update') {
            $updated = $receipts->apply(EvolutionInboundMessage::receiptsFromWebhookPayload($payload));

            return response()->json(['status' => $updated > 0 ? 'updated' : 'ignored']);
        }

        if ($event === 'connection.update') {
            $this->logConnection($instance, $payload);

            return response()->json(['status' => 'ok']);
        }

        $stored = 0;

        foreach (EvolutionInboundMessage::fromWebhookPayload($payload) as $inbound) {
            if ($recorder->record($inbound) !== null) {
                $stored++;
            }
        }

        return response()->json(['status' => $stored > 0 ? 'stored' : 'ignored']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function logConnection(string $instance, array $payload): void
    {
        $state = mb_strtolower((string) ($payload['data']['state'] ?? ''));

        if ($state === EvolutionApi::STATE_CLOSED) {
            Log::warning('Asistente WhatsApp: el número de Evolution se desvinculó', ['instance' => $instance]);
        } elseif ($state === EvolutionApi::STATE_OPEN) {
            Log::info('Asistente WhatsApp: número de Evolution vinculado', ['instance' => $instance]);
        }
    }
}
