<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExternalWhatsappHandoffFileRequest;
use App\Http\Requests\StoreExternalWhatsappHandoffRequest;
use App\Models\ApiClient;
use App\Models\WhatsappConversation;
use App\Services\WhatsappAgent\ExternalWhatsappHandoffReceiver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Derivaciones de Sol2 (Tu Dr. En Casa): la opción «Gestión de medicamentos» pasa el caso a la Bandeja de WhatsApp
 * de Farmadoc, donde lo atiende un analista desde el número de Farmadoc. Exige el permiso «derivaciones-sol2».
 */
class ExternalWhatsappHandoffController extends Controller
{
    public function store(StoreExternalWhatsappHandoffRequest $request, ExternalWhatsappHandoffReceiver $receiver): JsonResponse
    {
        $client = $this->client($request);

        if ($client === null) {
            return $this->json(['message' => 'Este cliente API no tiene permiso para este recurso.'], 403);
        }

        $result = $receiver->receive($request->validated(), $client);

        return $this->json([
            'message' => $result['created'] ? 'Caso recibido en la Bandeja de WhatsApp de Farmadoc.' : 'El caso ya estaba recibido.',
            'created' => $result['created'],
            'data' => $this->payload($result['conversation'], (string) $request->validated('reference')),
        ], $result['created'] ? 201 : 200);
    }

    public function storeFile(StoreExternalWhatsappHandoffFileRequest $request, string $reference, ExternalWhatsappHandoffReceiver $receiver): JsonResponse
    {
        if (preg_match(StoreExternalWhatsappHandoffRequest::REFERENCE_PATTERN, $reference) !== 1) {
            return $this->json(['message' => 'La referencia del caso no es válida.'], 404);
        }

        $result = $receiver->attachFile($reference, $request->validated());

        if ($result === null) {
            return $this->json(['message' => 'No existe un caso derivado con esa referencia.'], 404);
        }

        return $this->json([
            'message' => $result['created'] ? 'Archivo agregado al caso.' : 'El archivo ya estaba en el caso.',
            'created' => $result['created'],
            'data' => ['message_id' => (int) $result['message']->getKey()],
        ], $result['created'] ? 201 : 200);
    }

    private function client(Request $request): ?ApiClient
    {
        $client = $request->attributes->get('apiClient');

        return $client instanceof ApiClient ? $client : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WhatsappConversation $conversation, string $reference): array
    {
        return [
            'reference' => $reference,
            'conversation_id' => (int) $conversation->getKey(),
            'status' => $conversation->status?->value,
            'off_hours' => (bool) $conversation->escalated_off_hours,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'no-store, private');
    }
}
