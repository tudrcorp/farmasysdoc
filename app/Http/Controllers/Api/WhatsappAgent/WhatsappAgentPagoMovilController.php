<?php

namespace App\Http\Controllers\Api\WhatsappAgent;

use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsappAgent\ConciliateWhatsappPagoMovilRequest;
use App\Http\Requests\WhatsappAgent\QuoteWhatsappPagoMovilRequest;
use App\Models\WhatsappConversation;
use App\Services\WhatsappAgent\WhatsappPagoMovilService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Herramientas de pago móvil del asistente (n8n): datos de la sucursal con el monto exacto, y conciliación con el BDV.
 */
class WhatsappAgentPagoMovilController extends Controller
{
    public function quote(QuoteWhatsappPagoMovilRequest $request, WhatsappConversation $conversation, WhatsappPagoMovilService $service): JsonResponse
    {
        if ($blocked = $this->blocked($conversation)) {
            return $blocked;
        }

        $branchId = $request->validated('branch_id');

        return response()->json([
            ...$service->quote($conversation, $branchId !== null ? (int) $branchId : null),
            'instruction' => 'Envía al cliente message_for_customer tal cual (puedes saludarlo antes). Si excluded_items no está vacío, aclárale que esos productos no están incluidos en el monto. No inventes otros datos de pago.',
        ]);
    }

    public function conciliate(ConciliateWhatsappPagoMovilRequest $request, WhatsappConversation $conversation, WhatsappPagoMovilService $service): JsonResponse
    {
        if ($blocked = $this->blocked($conversation)) {
            return $blocked;
        }

        $data = $request->validated();

        return response()->json($service->conciliate($conversation, [
            'payer_phone' => $data['payer_phone'],
            'payer_document' => $data['payer_document'] ?? null,
            'reading_id' => isset($data['reading_id']) ? (int) $data['reading_id'] : null,
            'reference' => $data['reference'] ?? null,
            'amount' => $data['amount'] ?? null,
            'date' => $data['date'] ?? null,
            'bank' => $data['bank'] ?? null,
        ]));
    }

    private function blocked(WhatsappConversation $conversation): ?JsonResponse
    {
        if ($conversation->isOpen() && $conversation->isHandledByAgent()) {
            return null;
        }

        return response()->json([
            'message' => 'Un analista está atendiendo esta conversación (o ya se cerró). No gestiones el pago.',
        ], Response::HTTP_CONFLICT);
    }
}
