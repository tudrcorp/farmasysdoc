<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappFulfillmentType;
use App\Enums\WhatsappImageKind;
use App\Enums\WhatsappMessageAuthor;
use App\Enums\VenezuelanPagoMovilBank;
use App\Enums\WhatsappMessageType;
use App\Filament\Resources\Sales\Actions\CashRegisterAction;
use App\Http\Requests\BdvConciliation\GetMovementRequest;
use App\Jobs\RetryWhatsappPagoMovilConciliationJob;
use App\Models\Branch;
use App\Models\ConciliationBdv;
use App\Models\PosHeldSale;
use App\Models\PrescriptionReading;
use App\Models\User;
use App\Models\WhatsappAgentSetting;
use App\Models\WhatsappConversation;
use App\Models\WhatsappConversationItem;
use App\Models\WhatsappMessage;
use App\Services\Audit\AuditLogger;
use App\Services\BdvConciliation\BdvPagomovilConciliationService;
use App\Services\Dolar\DolarApiDolaresService;
use App\Support\Finance\BcvRate;
use App\Support\WhatsappAgent\PagoMovilFormat;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pago móvil gestionado por el asistente (MariamIA):
 *
 * 1. {@see quote()}: datos de la sucursal (BDV, teléfono, RIF) y el monto EXACTO en Bs, calculado igual que la caja
 *    (descuento comercial del cliente, IVA y redondeo fiscal) con la tasa del día, que queda congelada.
 * 2. {@see conciliate()}: con la captura que leyó MariamIA y el teléfono desde el que pagó el cliente, valida
 *    (monto exacto, referencia no usada, fecha reciente, pagado a la sucursal correcta) y concilia con el BDV.
 * 3. Conciliado: deja la venta en «Ventas en pausa» marcada como venta de MariamIA con el pago ya conciliado
 *    (la caja no vuelve a pedir conciliación) y pasa el pedido al analista. Si el banco aún no lo refleja,
 *    reintenta solo; si no aparece, lo pasa a un analista.
 */
final class WhatsappPagoMovilService
{
    public const STATUS_AWAITING = 'awaiting_payment';

    public const STATUS_VERIFYING = 'verifying';

    public const STATUS_CONCILIATED = 'conciliated';

    public const STATUS_FAILED = 'failed';

    public const BANK_NAME = 'Banco de Venezuela';

    public const BANK_CODE = '0102';

    /** Intentos de conciliación por conversación antes de pasarla a una persona. */
    public const MAX_ATTEMPTS = 5;

    /** Reintentos automáticos cuando el BDV todavía no refleja el pago (segundos desde el intento anterior). */
    public const RETRY_DELAYS = [120, 300];

    /** Un pago más viejo que esto no se acepta como pago de este pedido. */
    public const MAX_PAYMENT_AGE_DAYS = 3;

    public function __construct(
        private readonly BdvPagomovilConciliationService $bdv,
        private readonly WhatsappOrderConfirmer $confirmer,
        private readonly WhatsappConversationEscalator $escalator,
        private readonly WhatsappConversationConverter $converter,
    ) {}

    /**
     * Datos del pago móvil de la sucursal y monto exacto del pedido.
     *
     * @return array{branch_id: int, branch: string, bank: string, bank_code: string, phone: string, rif: string|null, holder: string|null, amount_ves: string, amount_ves_text: string, amount_usd: float, rate: float, excluded_items: list<string>, message_for_customer: string}
     */
    public function quote(WhatsappConversation $conversation, ?int $branchId): array
    {
        $conversation->loadMissing(['contact', 'items.product']);
        $this->assertOpen($conversation);

        $current = $conversation->pago_movil ?? [];

        if (($current['status'] ?? null) === self::STATUS_CONCILIATED) {
            throw ValidationException::withMessages(['pago_movil' => 'El pago móvil de este pedido ya está conciliado (ref. '.($current['reference'] ?? '—').'). No pidas otro pago.']);
        }

        $clientId = $conversation->contact?->client_id;

        if ($clientId === null) {
            throw ValidationException::withMessages(['client' => 'Primero registra al cliente con registrar_cliente (nombre, apellido y cédula): el monto depende de sus descuentos.']);
        }

        $branch = $this->resolveBranch($conversation, $branchId);
        $destinationPhone = PagoMovilFormat::phone($branch->pm_conciliation_phone);

        if ($destinationPhone === null) {
            throw ValidationException::withMessages(['branch_id' => 'La sucursal '.$branch->name.' no tiene teléfono de Pago Móvil configurado. Ofrece otra sucursal o pasa el chat a un analista.']);
        }

        [$lines, $excluded] = $this->cartLines($conversation);

        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'El pedido no tiene productos del inventario. Agrégalos con agregar_al_pedido antes de pedir el pago.']);
        }

        $rate = $this->todayRate();
        $totals = CashRegisterAction::pagoMovilQuote($lines, (int) $branch->getKey(), (int) $clientId, $rate);

        if ($totals === null || $totals['document_total_ves'] <= 0) {
            throw ValidationException::withMessages(['items' => 'No se pudo calcular el monto del pedido en esa sucursal. Pasa el chat a un analista.']);
        }

        $amountVes = PagoMovilFormat::amountForBdv($totals['document_total_ves']);
        $rif = PagoMovilFormat::rifForDisplay($branch->tax_id);
        $holder = filled($branch->legal_name) ? (string) $branch->legal_name : (string) $branch->name;

        $conversation->forceFill([
            'branch_id' => $branch->getKey(),
            'pago_movil' => [
                'status' => self::STATUS_AWAITING,
                'branch_id' => (int) $branch->getKey(),
                'branch' => (string) $branch->name,
                'destination_phone' => $destinationPhone,
                'amount_ves' => $amountVes,
                'amount_usd' => $totals['document_total_usd'],
                'rate' => $rate,
                'client_id' => (int) $clientId,
                'lines' => $lines,
                'quoted_at' => now()->toIso8601String(),
                'attempts' => (int) ($current['attempts'] ?? 0),
            ],
        ])->save();

        $message = implode("\n", array_filter([
            'Datos para su *Pago Móvil*:',
            'Banco: '.self::BANK_NAME.' ('.self::BANK_CODE.')',
            'Teléfono: '.$destinationPhone,
            $rif !== null ? 'RIF: '.$rif : null,
            'Monto exacto: *'.PagoMovilFormat::bolivares((float) $amountVes).'*',
            '',
            'Por favor pague el monto exacto. Cuando lo haga, envíeme la captura del pago y el número de teléfono desde el que pagó.',
        ], static fn (?string $line): bool => $line !== null));

        AuditLogger::record(
            'whatsapp_pago_movil_quoted',
            'WhatsApp · Datos de Pago Móvil enviados: '.$branch->name.' · '.PagoMovilFormat::bolivares((float) $amountVes),
            WhatsappConversation::class,
            $conversation->getKey(),
            $conversation->contact?->displayName(),
            ['module' => 'whatsapp_agent', 'branch_id' => $branch->getKey(), 'amount_ves' => $amountVes, 'rate' => $rate],
        );

        return [
            'branch_id' => (int) $branch->getKey(),
            'branch' => (string) $branch->name,
            'bank' => self::BANK_NAME,
            'bank_code' => self::BANK_CODE,
            'phone' => $destinationPhone,
            'rif' => $rif,
            'holder' => $holder,
            'amount_ves' => $amountVes,
            'amount_ves_text' => PagoMovilFormat::bolivares((float) $amountVes),
            'amount_usd' => $totals['document_total_usd'],
            'rate' => $rate,
            'excluded_items' => $excluded,
            'message_for_customer' => $message,
        ];
    }

    /**
     * Concilia el pago con el BDV.
     *
     * @param  array{payer_phone?: string|null, payer_document?: string|null, reading_id?: int|null, reference?: string|null, amount?: string|null, date?: string|null, bank?: string|null}  $input
     * @return array{status: string, message: string, missing?: list<string>, reference?: string, amount_ves?: string, expected_amount_ves?: string, handed_to_analyst?: bool}
     */
    public function conciliate(WhatsappConversation $conversation, array $input): array
    {
        try {
            return Cache::lock('whatsapp-pago-movil:'.$conversation->getKey(), 90)
                ->block(10, fn (): array => $this->conciliateLocked($conversation->refresh(), $input, retryAttempt: null));
        } catch (LockTimeoutException) {
            return ['status' => self::STATUS_VERIFYING, 'message' => 'Ya estoy verificando ese pago. Dile al cliente que espere un momento.'];
        }
    }

    /**
     * Lo que «Conciliar pago móvil» de la bandeja trae ya escrito: el último intento o lo que el asistente leyó de la captura.
     *
     * @return array{reference: ?string, amount: ?string, date: string, bank: ?string, payer_phone: ?string, payer_document: ?string, branch_id: ?int, notify_customer: bool, accept_difference: bool}
     */
    public function analystDefaults(WhatsappConversation $conversation): array
    {
        $conversation->loadMissing(['contact', 'prescriptionReadings']);
        $state = $conversation->pago_movil ?? [];
        $reading = $this->paymentReading($conversation, isset($state['reading_id']) ? (int) $state['reading_id'] : null);
        $proof = is_array($reading?->payment_data) ? $reading->payment_data : [];

        $amount = PagoMovilFormat::amount($proof['amount_value'] ?? null) ?? PagoMovilFormat::amount($proof['amount'] ?? null)
            ?? (filled($state['amount_ves'] ?? null) ? (float) $state['amount_ves'] : null);

        return [
            'reference' => PagoMovilFormat::reference($state['reference'] ?? null) ?? PagoMovilFormat::reference($proof['reference'] ?? null),
            'amount' => $amount !== null ? PagoMovilFormat::amountForBdv($amount) : null,
            'date' => PagoMovilFormat::date($state['paid_on'] ?? null) ?? PagoMovilFormat::date($proof['date_iso'] ?? null) ?? PagoMovilFormat::date($proof['date'] ?? null) ?? now()->format('Y-m-d'),
            'bank' => (PagoMovilFormat::bank($state['origin_bank'] ?? null) ?? PagoMovilFormat::bank($proof['bank'] ?? null))?->value,
            'payer_phone' => PagoMovilFormat::phone($state['payer_phone'] ?? null) ?? PagoMovilFormat::phone($proof['origin_phone'] ?? null),
            'payer_document' => PagoMovilFormat::document(null, $state['payer_document'] ?? null)
                ?? PagoMovilFormat::document($conversation->contact?->document_type, $conversation->contact?->document_number),
            'branch_id' => isset($state['branch_id']) ? (int) $state['branch_id'] : ($conversation->branch_id !== null ? (int) $conversation->branch_id : null),
            'notify_customer' => true,
            'accept_difference' => false,
        ];
    }

    /**
     * Conciliación hecha por el analista desde la bandeja: los datos los revisa una persona, así que no hay
     * tope de intentos ni reintentos automáticos (la respuesta del BDV se ve en el momento) y no se escala:
     * el chat ya lo tiene el analista. Si el asistente no calculó el monto, vale el que el analista escribe.
     *
     * @param  array{branch_id?: int|string|null, amount?: string|null, reference?: string|null, date?: string|null, bank?: string|null, payer_phone?: string|null, payer_document?: string|null, notify_customer?: bool, accept_difference?: bool}  $input
     * @return array{status: string, message: string, reference?: string, amount_ves?: string, expected_amount_ves?: string, missing?: list<string>}
     */
    public function conciliateByAnalyst(WhatsappConversation $conversation, User $analyst, array $input): array
    {
        try {
            return Cache::lock('whatsapp-pago-movil:'.$conversation->getKey(), 90)
                ->block(10, fn (): array => $this->analystConciliateLocked($conversation->refresh(), $analyst, $input));
        } catch (LockTimeoutException) {
            return ['status' => self::STATUS_VERIFYING, 'message' => 'Ya se está verificando un pago de esta conversación. Espera unos segundos e inténtalo de nuevo.'];
        }
    }

    /**
     * Reintento automático (el BDV a veces tarda unos minutos en reflejar el pago).
     */
    public function retry(WhatsappConversation $conversation, int $attempt): void
    {
        try {
            Cache::lock('whatsapp-pago-movil:'.$conversation->getKey(), 90)
                ->block(10, function () use ($conversation, $attempt): void {
                    $conversation->refresh();
                    $state = $conversation->pago_movil ?? [];

                    if (($state['status'] ?? null) !== self::STATUS_VERIFYING || ! is_array($state['pending'] ?? null) || ! $conversation->isOpen()) {
                        return;
                    }

                    $result = $this->conciliateLocked($conversation, $state['pending'], retryAttempt: $attempt);

                    if ($result['status'] === self::STATUS_CONCILIATED) {
                        $this->tellCustomer($conversation, $this->conciliatedMessageForCustomer($conversation));
                    } elseif ($result['status'] === self::STATUS_FAILED) {
                        $this->tellCustomer($conversation, 'No pude confirmar su pago móvil automáticamente. Ya le pasé su caso a una persona del equipo, que lo revisará en breve. Gracias por su paciencia.');
                    }
                });
        } catch (LockTimeoutException) {
            RetryWhatsappPagoMovilConciliationJob::dispatch((int) $conversation->getKey(), $attempt)->delay(now()->addSeconds(30));
        }
    }

    /**
     * Datos del pago para la caja y para la venta (nota «Venta de MariamIA»), si está conciliado.
     *
     * @return array{reference: string, amount_ves: string, rate: float, conciliation_id: int|null, branch_id: int}|null
     */
    public static function conciliatedPayment(WhatsappConversation $conversation): ?array
    {
        $state = $conversation->pago_movil ?? [];

        if (($state['status'] ?? null) !== self::STATUS_CONCILIATED || blank($state['reference'] ?? null)) {
            return null;
        }

        return [
            'reference' => (string) $state['reference'],
            'amount_ves' => (string) $state['amount_ves'],
            'rate' => (float) ($state['rate'] ?? 0),
            'conciliation_id' => isset($state['conciliation_id']) ? (int) $state['conciliation_id'] : null,
            'branch_id' => (int) ($state['branch_id'] ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: string, message: string, missing?: list<string>, reference?: string, amount_ves?: string, expected_amount_ves?: string, handed_to_analyst?: bool}
     */
    private function conciliateLocked(WhatsappConversation $conversation, array $input, ?int $retryAttempt): array
    {
        $conversation->loadMissing(['contact', 'items.product', 'prescriptionReadings']);
        $state = $conversation->pago_movil ?? [];

        if (($state['status'] ?? null) === self::STATUS_CONCILIATED) {
            return [
                'status' => self::STATUS_CONCILIATED,
                'message' => 'Este pago ya estaba conciliado (ref. '.($state['reference'] ?? '—').'). Confírmale al cliente y no pidas otro pago.',
                'reference' => (string) ($state['reference'] ?? ''),
                'amount_ves' => (string) ($state['amount_ves'] ?? ''),
            ];
        }

        if (! $conversation->isOpen()) {
            return ['status' => self::STATUS_FAILED, 'message' => 'La conversación ya está cerrada.'];
        }

        if (! in_array($state['status'] ?? null, [self::STATUS_AWAITING, self::STATUS_VERIFYING, self::STATUS_FAILED], true) || blank($state['amount_ves'] ?? null)) {
            return ['status' => 'no_quote', 'message' => 'Antes de conciliar usa datos_pago_movil para darle al cliente los datos y el monto exacto.'];
        }

        if ($retryAttempt === null && (int) ($state['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            return $this->giveUp($conversation, 'Pago Móvil: se agotaron los '.self::MAX_ATTEMPTS.' intentos de conciliación con el BDV.');
        }

        $expected = (float) $state['amount_ves'];
        $cartCheck = $this->cartStillMatches($conversation, $state);

        if ($cartCheck !== null) {
            return $cartCheck;
        }

        $reading = $this->paymentReading($conversation, isset($input['reading_id']) ? (int) $input['reading_id'] : null);
        $proof = is_array($reading?->payment_data) ? $reading->payment_data : [];

        $reference = PagoMovilFormat::reference($input['reference'] ?? null) ?? PagoMovilFormat::reference($proof['reference'] ?? null);
        $amount = PagoMovilFormat::amount($input['amount'] ?? null) ?? PagoMovilFormat::amount($proof['amount_value'] ?? null) ?? PagoMovilFormat::amount($proof['amount'] ?? null);
        $date = PagoMovilFormat::date($input['date'] ?? null) ?? PagoMovilFormat::date($proof['date_iso'] ?? null) ?? PagoMovilFormat::date($proof['date'] ?? null);
        $bank = PagoMovilFormat::bank($input['bank'] ?? null) ?? PagoMovilFormat::bank($proof['bank'] ?? null);
        $payerPhone = PagoMovilFormat::phone($input['payer_phone'] ?? null) ?? PagoMovilFormat::phone($proof['origin_phone'] ?? null) ?? PagoMovilFormat::phone($state['payer_phone'] ?? null);
        $payerDocument = PagoMovilFormat::document(null, $input['payer_document'] ?? null)
            ?? PagoMovilFormat::document($conversation->contact?->document_type, $conversation->contact?->document_number);

        $missing = array_keys(array_filter([
            'captura_del_pago' => $reading === null && $reference === null && $amount === null,
            'referencia' => $reference === null,
            'monto' => $amount === null,
            'fecha' => $date === null,
            'banco_de_origen' => $bank === null,
            'telefono_del_pagador' => $payerPhone === null,
            'cedula_del_pagador' => $payerDocument === null,
        ]));

        if ($missing !== []) {
            return [
                'status' => 'missing_data',
                'missing' => $missing,
                'message' => 'Faltan datos para conciliar: '.implode(', ', str_replace('_', ' ', $missing)).'. Pídeselos al cliente (si la captura no se lee, pide otra más clara). No lo confirmes todavía.',
            ];
        }

        if ((int) round($amount * 100) !== (int) round($expected * 100)) {
            return [
                'status' => 'amount_mismatch',
                'amount_ves' => PagoMovilFormat::amountForBdv($amount),
                'expected_amount_ves' => PagoMovilFormat::amountForBdv($expected),
                'message' => 'El monto pagado ('.PagoMovilFormat::bolivares($amount).') no es el monto exacto del pedido ('.PagoMovilFormat::bolivares($expected).'). El BDV solo concilia el monto exacto: explícale al cliente con amabilidad y pasa el chat a un analista para resolver la diferencia.',
            ];
        }

        $paidOn = Carbon::parse($date);

        if ($paidOn->greaterThan(now()->addDay()->endOfDay()) || $paidOn->lessThan(now()->subDays(self::MAX_PAYMENT_AGE_DAYS)->startOfDay())) {
            return ['status' => 'invalid_date', 'message' => 'La fecha del pago ('.$paidOn->format('d/m/Y').') no corresponde a este pedido. Pide al cliente la captura del pago que hizo para este pedido.'];
        }

        $destinationOnProof = PagoMovilFormat::phone($proof['destination_phone'] ?? null) ?? PagoMovilFormat::phone($proof['destination'] ?? null);

        if ($destinationOnProof !== null && $destinationOnProof !== $state['destination_phone']) {
            return ['status' => 'wrong_destination', 'message' => 'La captura muestra un pago al '.$destinationOnProof.', pero el de la sucursal es '.$state['destination_phone'].'. Verifica con el cliente y pasa el chat a un analista.'];
        }

        if ($this->referenceAlreadyUsed($reference, $conversation, $state)) {
            return ['status' => 'reference_used', 'message' => 'Esa referencia ('.$reference.') ya se usó en otro pago. No la confirmes: pide al cliente la captura correcta o pasa el chat a un analista.'];
        }

        $payload = [
            'branch_id' => (int) $state['branch_id'],
            'cedulaPagador' => $payerDocument,
            'telefonoPagador' => $payerPhone,
            'telefonoDestino' => (string) $state['destination_phone'],
            'referencia' => $reference,
            'fechaPago' => $paidOn->format('Y-m-d'),
            'importe' => PagoMovilFormat::amountForBdv($expected),
            'bancoOrigen' => $bank->value,
            'reqCed' => false,
        ];

        $validator = Validator::make($payload, (new GetMovementRequest)->rules());

        if ($validator->fails()) {
            return ['status' => 'missing_data', 'message' => 'Algún dato del pago no es válido: '.implode(' ', $validator->errors()->all()).' Pídele al cliente que lo confirme.'];
        }

        $attempts = (int) ($state['attempts'] ?? 0) + 1;
        $agentName = WhatsappAgentSetting::current()->agentDisplayName();

        try {
            $outcome = $this->bdv->conciliate($payload, null, $agentName.' (WhatsApp)');
        } catch (Throwable $exception) {
            report($exception);
            $outcome = ['success' => false, 'record' => null, 'user_message' => 'Error al consultar el BDV.'];
        }

        $base = [
            ...$state,
            'attempts' => $attempts,
            'reference' => $reference,
            'payer_phone' => $payerPhone,
            'payer_document' => $payerDocument,
            'origin_bank' => $bank->value,
            'paid_on' => $paidOn->format('Y-m-d'),
            'reading_id' => $reading?->getKey(),
            'last_attempt_at' => now()->toIso8601String(),
            'last_bdv_message' => mb_substr((string) ($outcome['user_message'] ?? ''), 0, 255),
        ];

        if ($outcome['success'] === true) {
            return $this->markConciliated($conversation, $base, $outcome['record'] ?? null, $reading);
        }

        $nextRetry = $retryAttempt === null ? 0 : $retryAttempt + 1;

        if ($nextRetry < count(self::RETRY_DELAYS) && $attempts <= self::MAX_ATTEMPTS + count(self::RETRY_DELAYS)) {
            $conversation->forceFill(['pago_movil' => [...$base, 'status' => self::STATUS_VERIFYING, 'pending' => $input]])->save();
            RetryWhatsappPagoMovilConciliationJob::dispatch((int) $conversation->getKey(), $nextRetry)
                ->delay(now()->addSeconds(self::RETRY_DELAYS[$nextRetry]));

            return [
                'status' => self::STATUS_VERIFYING,
                'reference' => $reference,
                'message' => 'El BDV todavía no refleja el pago (a veces tarda unos minutos). Dile al cliente que lo estás verificando y que le avisas apenas se confirme; el sistema reintenta solo. No le pidas que pague de nuevo.',
            ];
        }

        $conversation->forceFill(['pago_movil' => [...$base, 'status' => self::STATUS_FAILED, 'pending' => null]])->save();

        return $this->giveUp($conversation, 'Pago Móvil no conciliado por el BDV (ref. '.$reference.', '.PagoMovilFormat::bolivares($expected).'): '.($outcome['user_message'] ?? 'sin respuesta').'. Verificar manualmente.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: string, message: string, reference?: string, amount_ves?: string, expected_amount_ves?: string, missing?: list<string>}
     */
    private function analystConciliateLocked(WhatsappConversation $conversation, User $analyst, array $input): array
    {
        $conversation->loadMissing(['contact', 'items.product', 'prescriptionReadings']);
        $state = $conversation->pago_movil ?? [];

        if (($state['status'] ?? null) === self::STATUS_CONCILIATED) {
            return [
                'status' => self::STATUS_CONCILIATED,
                'message' => 'Este pago ya estaba conciliado (ref. '.($state['reference'] ?? '—').').',
                'reference' => (string) ($state['reference'] ?? ''),
                'amount_ves' => (string) ($state['amount_ves'] ?? ''),
            ];
        }

        if (! $conversation->isOpen()) {
            return ['status' => self::STATUS_FAILED, 'message' => 'La conversación ya está cerrada.'];
        }

        $branchId = isset($state['branch_id']) ? (int) $state['branch_id'] : (int) ($input['branch_id'] ?? 0);
        $branch = $branchId > 0 ? Branch::query()->find($branchId) : null;

        if (! $branch instanceof Branch) {
            return ['status' => 'missing_data', 'missing' => ['sucursal'], 'message' => 'Elige la sucursal a la que el cliente hizo el pago móvil.'];
        }

        $destinationPhone = PagoMovilFormat::phone($state['destination_phone'] ?? null) ?? PagoMovilFormat::phone($branch->pm_conciliation_phone);

        if ($destinationPhone === null) {
            return ['status' => 'missing_data', 'missing' => ['sucursal'], 'message' => 'La sucursal '.$branch->name.' no tiene teléfono de Pago Móvil configurado en su ficha.'];
        }

        $reading = $this->paymentReading($conversation, isset($state['reading_id']) ? (int) $state['reading_id'] : null);
        $reference = PagoMovilFormat::reference($input['reference'] ?? null);
        $amount = PagoMovilFormat::amount($input['amount'] ?? null);
        $date = PagoMovilFormat::date($input['date'] ?? null);
        $bank = filled($input['bank'] ?? null) ? (VenezuelanPagoMovilBank::tryFrom((string) $input['bank']) ?? PagoMovilFormat::bank($input['bank'])) : null;
        $payerPhone = PagoMovilFormat::phone($input['payer_phone'] ?? null);
        $payerDocument = PagoMovilFormat::document(null, $input['payer_document'] ?? null);

        $missing = array_keys(array_filter([
            'referencia' => $reference === null,
            'monto' => $amount === null,
            'fecha' => $date === null,
            'banco de origen' => $bank === null,
            'teléfono del pagador' => $payerPhone === null,
            'cédula del pagador' => $payerDocument === null,
        ]));

        if ($missing !== []) {
            return ['status' => 'missing_data', 'missing' => $missing, 'message' => 'Revisa estos datos: '.implode(', ', $missing).'.'];
        }

        $expected = filled($state['amount_ves'] ?? null) ? (float) $state['amount_ves'] : null;

        if ($expected !== null && (int) round($amount * 100) !== (int) round($expected * 100) && ! (bool) ($input['accept_difference'] ?? false)) {
            return [
                'status' => 'amount_mismatch',
                'amount_ves' => PagoMovilFormat::amountForBdv($amount),
                'expected_amount_ves' => PagoMovilFormat::amountForBdv($expected),
                'message' => 'El monto escrito ('.PagoMovilFormat::bolivares($amount).') no es el del pedido ('.PagoMovilFormat::bolivares($expected).'). Si el cliente pagó otro monto, marca «Conciliar por el monto que pagó el cliente».',
            ];
        }

        $paidOn = Carbon::parse($date);

        if ($paidOn->greaterThan(now()->endOfDay()) || $paidOn->lessThan(now()->subDays(self::MAX_PAYMENT_AGE_DAYS)->startOfDay())) {
            return ['status' => 'invalid_date', 'message' => 'La fecha del pago debe estar entre los últimos '.self::MAX_PAYMENT_AGE_DAYS.' días y hoy.'];
        }

        if ($this->referenceAlreadyUsed($reference, $conversation, $state)) {
            return ['status' => 'reference_used', 'message' => 'La referencia '.$reference.' ya se usó en otro pago conciliado. Verifica la captura con el cliente.'];
        }

        $payload = [
            'branch_id' => (int) $branch->getKey(),
            'cedulaPagador' => $payerDocument,
            'telefonoPagador' => $payerPhone,
            'telefonoDestino' => $destinationPhone,
            'referencia' => $reference,
            'fechaPago' => $paidOn->format('Y-m-d'),
            'importe' => PagoMovilFormat::amountForBdv($amount),
            'bancoOrigen' => $bank->value,
            'reqCed' => false,
        ];

        $validator = Validator::make($payload, (new GetMovementRequest)->rules());

        if ($validator->fails()) {
            return ['status' => 'missing_data', 'message' => 'Algún dato no es válido: '.implode(' ', $validator->errors()->all())];
        }

        try {
            $outcome = $this->bdv->conciliate($payload, $analyst, null);
        } catch (Throwable $exception) {
            report($exception);
            $outcome = ['success' => false, 'record' => null, 'user_message' => 'Error al consultar el BDV.'];
        }

        $rate = (float) ($state['rate'] ?? 0);

        if ($rate <= 0) {
            try {
                $rate = $this->todayRate();
            } catch (ValidationException) {
                $rate = 0.0;
            }
        }

        $base = [
            ...$state,
            'branch_id' => (int) $branch->getKey(),
            'branch' => (string) $branch->name,
            'destination_phone' => $destinationPhone,
            'amount_ves' => PagoMovilFormat::amountForBdv($amount),
            'expected_amount_ves' => $expected !== null ? PagoMovilFormat::amountForBdv($expected) : null,
            'rate' => $rate,
            'attempts' => (int) ($state['attempts'] ?? 0) + 1,
            'reference' => $reference,
            'payer_phone' => $payerPhone,
            'payer_document' => $payerDocument,
            'origin_bank' => $bank->value,
            'paid_on' => $paidOn->format('Y-m-d'),
            'reading_id' => $reading?->getKey(),
            'last_attempt_at' => now()->toIso8601String(),
            'last_bdv_message' => mb_substr((string) ($outcome['user_message'] ?? ''), 0, 255),
            'checked_by_user_id' => (int) $analyst->getKey(),
            'checked_by' => (string) $analyst->name,
            'pending' => null,
        ];

        if ($outcome['success'] === true) {
            return $this->markConciliated($conversation, $base, $outcome['record'] ?? null, $reading, $analyst, (bool) ($input['notify_customer'] ?? false));
        }

        $conversation->forceFill(['pago_movil' => [...$base, 'status' => self::STATUS_FAILED]])->save();

        AuditLogger::record(
            'whatsapp_pago_movil_not_found',
            'WhatsApp · Pago Móvil no conciliado por el BDV (revisión del analista) · Ref. '.$reference,
            WhatsappConversation::class,
            $conversation->getKey(),
            $conversation->contact?->displayName(),
            ['module' => 'whatsapp_agent', 'branch_id' => $branch->getKey(), 'amount_ves' => $base['amount_ves'], 'bdv' => $base['last_bdv_message']],
        );

        return [
            'status' => self::STATUS_FAILED,
            'reference' => $reference,
            'message' => 'El BDV no confirmó el pago'.(filled($base['last_bdv_message']) ? ': '.$base['last_bdv_message'] : '.').' Revisa la referencia, el monto exacto, la fecha y el teléfono del pagador; si el pago es de hace minutos, inténtalo de nuevo en un rato.',
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{status: string, message: string, reference: string, amount_ves: string, handed_to_analyst: bool}
     */
    private function markConciliated(WhatsappConversation $conversation, array $state, mixed $record, ?PrescriptionReading $reading, ?User $analyst = null, bool $notifyCustomer = false): array
    {
        $conciliationId = $record instanceof ConciliationBdv ? (int) $record->getKey() : null;
        $amountText = PagoMovilFormat::bolivares((float) $state['amount_ves']);

        $conversation->forceFill([
            'payment_method_note' => 'Pago Móvil BDV conciliado · Ref. '.$state['reference'].' · '.$amountText,
            'pago_movil' => [
                ...$state,
                'status' => self::STATUS_CONCILIATED,
                'conciliation_id' => $conciliationId,
                'conciliated_at' => now()->toIso8601String(),
                'pending' => null,
            ],
        ])->save();

        if ($reading instanceof PrescriptionReading && $reading->validated_at === null) {
            $reading->forceFill(['validated_at' => now()])->save();
        }

        $this->systemNote($conversation, 'Pago Móvil conciliado con el BDV'.($analyst instanceof User ? ' por '.$analyst->name : '').' · Ref. '.$state['reference'].' · '.$amountText);

        AuditLogger::record(
            'whatsapp_pago_movil_conciliated',
            'WhatsApp · Pago Móvil conciliado con BDV'.($analyst instanceof User ? ' por '.$analyst->name : '').' · Ref. '.$state['reference'].' · '.$amountText,
            WhatsappConversation::class,
            $conversation->getKey(),
            $conversation->contact?->displayName(),
            ['module' => 'whatsapp_agent', 'conciliation_id' => $conciliationId, 'branch_id' => $state['branch_id'] ?? null, 'amount_ves' => $state['amount_ves']],
        );

        if ($analyst instanceof User) {
            return $this->finishAnalystConciliation($conversation->refresh(), $analyst, $notifyCustomer, (string) $state['reference'], (string) $state['amount_ves']);
        }

        $this->handToAnalyst($conversation->refresh());

        return [
            'status' => self::STATUS_CONCILIATED,
            'reference' => (string) $state['reference'],
            'amount_ves' => (string) $state['amount_ves'],
            'handed_to_analyst' => true,
            'message' => 'Pago conciliado con el BDV. Confírmale al cliente que recibimos su pago (ref. '.$state['reference'].', '.$amountText.') y que su pedido ya pasó al equipo para prepararlo. No pidas más pagos.',
        ];
    }

    /**
     * Venta en «Ventas en pausa» con el pago conciliado y aviso al analista para facturar y despachar.
     */
    private function handToAnalyst(WhatsappConversation $conversation): void
    {
        $payment = self::conciliatedPayment($conversation);
        $reason = 'Pago Móvil BDV conciliado por '.WhatsappAgentSetting::current()->agentDisplayName()
            .' (ref. '.($payment['reference'] ?? '—').', '.PagoMovilFormat::bolivares((float) ($payment['amount_ves'] ?? 0)).').';

        try {
            $heldSale = $conversation->pos_held_sale_id !== null
                ? PosHeldSale::query()->whereKey($conversation->pos_held_sale_id)->paused()->first()
                : null;

            if ($heldSale instanceof PosHeldSale) {
                $this->converter->applyConciliatedPagoMovil($heldSale, $conversation);
                $this->escalator->escalate($conversation->refresh(), $reason.' Facturar en caja y despachar.');

                return;
            }

            $fulfillment = $conversation->fulfillment_type;

            if ($fulfillment instanceof WhatsappFulfillmentType) {
                $this->confirmer->confirm(
                    $conversation,
                    $fulfillment,
                    $payment['branch_id'] ?? null,
                    $conversation->payment_method_note,
                    (string) ($conversation->summary ?: $reason),
                );

                return;
            }
        } catch (ValidationException $exception) {
            $reason .= ' No se pudo dejar la venta en pausa: '.implode(' ', array_merge(...array_values($exception->errors())));
        } catch (Throwable $exception) {
            report($exception);
            $reason .= ' No se pudo dejar la venta en pausa automáticamente.';
        }

        $this->escalator->escalate($conversation->refresh(), $reason.' Crear el pedido y facturar.');
    }

    /**
     * Cierre de la conciliación del analista: el pago queda en la venta en pausa (si existe) y, si lo pidió,
     * se le confirma al cliente a nombre del analista. No escala: el chat ya está con él.
     *
     * @return array{status: string, message: string, reference: string, amount_ves: string}
     */
    private function finishAnalystConciliation(WhatsappConversation $conversation, User $analyst, bool $notifyCustomer, string $reference, string $amountVes): array
    {
        $notes = [];

        try {
            $heldSale = $conversation->pos_held_sale_id !== null
                ? PosHeldSale::query()->whereKey($conversation->pos_held_sale_id)->paused()->first()
                : null;

            if ($heldSale instanceof PosHeldSale) {
                $this->converter->applyConciliatedPagoMovil($heldSale, $conversation);
                $notes[] = 'El pago quedó cargado en la venta en pausa.';
            }
        } catch (Throwable $exception) {
            report($exception);
            $notes[] = 'No se pudo cargar el pago en la venta en pausa: hazlo en caja.';
        }

        if ($notifyCustomer) {
            try {
                app(WhatsappOutboundMessenger::class)->queue($conversation->loadMissing('contact'), $this->conciliatedMessageForCustomer($conversation), WhatsappMessageAuthor::Analyst, $analyst);
                $notes[] = 'Se le confirmó al cliente por WhatsApp.';
            } catch (Throwable $exception) {
                report($exception);
                $notes[] = 'No se pudo avisar al cliente: escríbele desde el chat.';
            }
        }

        return [
            'status' => self::STATUS_CONCILIATED,
            'reference' => $reference,
            'amount_ves' => $amountVes,
            'message' => trim('Pago conciliado con el BDV (ref. '.$reference.', '.PagoMovilFormat::bolivares((float) $amountVes).'). '.implode(' ', $notes)),
        ];
    }

    /**
     * @return array{status: string, message: string, handed_to_analyst: bool}
     */
    private function giveUp(WhatsappConversation $conversation, string $reason): array
    {
        $this->escalator->escalate($conversation->refresh(), $reason);

        return [
            'status' => self::STATUS_FAILED,
            'handed_to_analyst' => true,
            'message' => 'No se pudo conciliar el pago automáticamente y el chat pasó a un analista. Dile al cliente, con calma, que una persona del equipo revisará su pago en breve. No le pidas que pague otra vez.',
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{status: string, message: string, expected_amount_ves?: string}|null
     */
    private function cartStillMatches(WhatsappConversation $conversation, array $state): ?array
    {
        [$lines] = $this->cartLines($conversation);

        if ($this->linesKey($lines) === $this->linesKey((array) ($state['lines'] ?? []))) {
            return null;
        }

        return [
            'status' => 'cart_changed',
            'message' => 'El pedido cambió después de dar el monto. Vuelve a usar datos_pago_movil para darle al cliente el monto nuevo antes de conciliar.',
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function referenceAlreadyUsed(string $reference, WhatsappConversation $conversation, array $state): bool
    {
        $usedInBdv = ConciliationBdv::query()
            ->where('bdv_http_status', 200)
            ->where(fn ($query) => $query->whereIn('bdv_code', ['00', '01', '1000', '200'])->orWhereNull('bdv_code'))
            ->where(fn ($query) => $query->where('reference', $reference)->orWhere('reference', 'like', '%'.$reference))
            ->when(isset($state['conciliation_id']), fn ($query) => $query->whereKeyNot((int) $state['conciliation_id']))
            ->exists();

        if ($usedInBdv) {
            return true;
        }

        return WhatsappConversation::query()
            ->whereKeyNot($conversation->getKey())
            ->where('pago_movil->status', self::STATUS_CONCILIATED)
            ->where('pago_movil->reference', $reference)
            ->exists();
    }

    private function paymentReading(WhatsappConversation $conversation, ?int $readingId): ?PrescriptionReading
    {
        $readings = $conversation->prescriptionReadings->where('image_kind', WhatsappImageKind::PaymentProof);

        if ($readingId !== null && $readingId > 0) {
            return $readings->firstWhere('id', $readingId);
        }

        return $readings->sortByDesc('id')->first();
    }

    /**
     * @return array{0: list<array{product_id: int, quantity: float}>, 1: list<string>}
     */
    private function cartLines(WhatsappConversation $conversation): array
    {
        $lines = [];
        $excluded = [];

        foreach ($conversation->items as $item) {
            /** @var WhatsappConversationItem $item */
            if ($item->product_id === null) {
                $excluded[] = (string) $item->requested_name;

                continue;
            }

            if ((float) $item->quantity > 0) {
                $lines[] = ['product_id' => (int) $item->product_id, 'quantity' => round((float) $item->quantity, 3), 'line_discount_percent' => null];
            }
        }

        usort($lines, static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);

        return [$lines, $excluded];
    }

    /**
     * @param  array<int, mixed>  $lines
     */
    private function linesKey(array $lines): string
    {
        $pairs = array_map(static fn (mixed $line): string => is_array($line) ? ((int) ($line['product_id'] ?? 0)).':'.number_format((float) ($line['quantity'] ?? 0), 3, '.', '') : '', $lines);
        sort($pairs);

        return implode('|', $pairs);
    }

    private function resolveBranch(WhatsappConversation $conversation, ?int $branchId): Branch
    {
        $active = Branch::query()->where('is_active', true);

        if ($branchId !== null && $branchId > 0) {
            $branch = (clone $active)->find($branchId);

            if ($branch instanceof Branch) {
                return $branch;
            }
        }

        if ($conversation->branch_id !== null && ($branch = (clone $active)->find($conversation->branch_id)) instanceof Branch) {
            return $branch;
        }

        $preferred = trim((string) ($conversation->state['preferred_branch'] ?? ''));

        if ($preferred !== '') {
            $matches = (clone $active)->where('name', 'like', '%'.$preferred.'%')->limit(2)->get();

            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        throw ValidationException::withMessages(['branch_id' => 'Pregúntale al cliente en qué sucursal prefiere pagar y vuelve a llamar con su branch_id (de la lista de sucursales del contexto).']);
    }

    private function todayRate(): float
    {
        $rate = BcvRate::truncateOrNull(app(DolarApiDolaresService::class)->getOfficialUsdToVesRate());

        if ($rate === null || $rate <= 0) {
            throw ValidationException::withMessages(['rate' => 'No hay tasa BCV disponible en este momento para calcular el monto en bolívares. Pasa el chat a un analista.']);
        }

        return $rate;
    }

    private function conciliatedMessageForCustomer(WhatsappConversation $conversation): string
    {
        $payment = self::conciliatedPayment($conversation);

        return '¡Listo! Ya confirmamos su Pago Móvil (ref. '.($payment['reference'] ?? '').', '.PagoMovilFormat::bolivares((float) ($payment['amount_ves'] ?? 0)).'). Su pedido ya pasó a nuestro equipo para prepararlo. ¡Gracias por su compra!';
    }

    private function tellCustomer(WhatsappConversation $conversation, string $text): void
    {
        try {
            app(WhatsappOutboundMessenger::class)->send($conversation, $text, WhatsappMessageAuthor::Agent);
        } catch (Throwable $exception) {
            Log::warning('Asistente WhatsApp: no se pudo avisar al cliente del pago móvil', ['conversation_id' => $conversation->getKey(), 'error' => $exception->getMessage()]);
        }
    }

    private function systemNote(WhatsappConversation $conversation, string $text): void
    {
        WhatsappMessage::query()->create([
            'whatsapp_conversation_id' => $conversation->getKey(),
            'author' => WhatsappMessageAuthor::System,
            'type' => WhatsappMessageType::Text,
            'body' => $text,
        ]);
    }

    private function assertOpen(WhatsappConversation $conversation): void
    {
        if (! $conversation->isOpen()) {
            throw ValidationException::withMessages(['conversation' => 'La conversación ya está cerrada.']);
        }
    }
}
