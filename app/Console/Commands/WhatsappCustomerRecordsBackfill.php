<?php

namespace App\Console\Commands;

use App\Enums\WhatsappFulfillmentType;
use App\Enums\WhatsappMessageAuthor;
use App\Models\PrescriptionReading;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\WhatsappAgent\ExternalWhatsappHandoffReceiver;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use Illuminate\Console\Command;

/**
 * Pasa al expediente lo que ya existe de los casos derivados desde Sol2 / Sol3: archivos enviados a Sol2,
 * récipes leídos y direcciones de pedidos con delivery. Sin --apply solo cuenta. Es idempotente.
 */
class WhatsappCustomerRecordsBackfill extends Command
{
    protected $signature = 'whatsapp:expedientes-historial {--apply : Escribe en la base (sin esto solo cuenta)}';

    protected $description = 'Crea los expedientes de los casos de Sol2 / Sol3 que ya existen (archivos, récipes y direcciones)';

    public function handle(WhatsappCustomerRecords $records): int
    {
        $apply = (bool) $this->option('apply');
        $conversations = WhatsappConversation::query()
            ->with('contact')
            ->where(fn ($query) => $query
                ->where('state->'.WhatsappConversation::AGENT_LOCK_KEY, ExternalWhatsappHandoffReceiver::SOURCE)
                ->orWhereNotNull('state->sol2_reference'))
            ->orderBy('id')
            ->get()
            ->filter(fn (WhatsappConversation $conversation): bool => WhatsappCustomerRecords::appliesTo($conversation));

        $counts = ['conversaciones' => $conversations->count(), 'archivos_sol2' => 0, 'recipes' => 0, 'direcciones' => 0];

        foreach ($conversations as $conversation) {
            $files = WhatsappMessage::query()
                ->where('whatsapp_conversation_id', $conversation->getKey())
                ->where('author', WhatsappMessageAuthor::Customer->value)
                ->where('provider_message_id', 'like', 'sol2-file:%')
                ->whereNotNull('media_path')
                ->get();

            $readings = PrescriptionReading::query()
                ->where('whatsapp_conversation_id', $conversation->getKey())
                ->whereNotNull('whatsapp_message_id')
                ->get()
                ->filter(fn (PrescriptionReading $reading): bool => $reading->isRecipe());

            $hasAddress = $conversation->fulfillment_type === WhatsappFulfillmentType::Delivery
                && $conversation->order_id !== null
                && (filled($conversation->delivery_address) || $conversation->delivery_latitude !== null);

            $counts['archivos_sol2'] += $files->count();
            $counts['recipes'] += $readings->count();
            $counts['direcciones'] += $hasAddress ? 1 : 0;

            if (! $apply) {
                continue;
            }

            $files->each(fn (WhatsappMessage $message) => $records->fileSol2Attachment($message));
            $readings->each(fn (PrescriptionReading $reading) => $records->fileRecipeReading($reading));

            if ($hasAddress) {
                $records->rememberAddress($conversation, null, countUse: false);
            }
        }

        $this->table(['Concepto', 'Cantidad'], collect($counts)->map(fn (int $value, string $key): array => [$key, $value])->values()->all());
        $this->info($apply ? 'Listo: expedientes actualizados (lo que ya estaba no se duplica).' : 'Simulación: no se escribió nada. Corra con --apply para crear los expedientes.');

        return self::SUCCESS;
    }
}
