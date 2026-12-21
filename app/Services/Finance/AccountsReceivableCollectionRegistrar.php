<?php

namespace App\Services\Finance;

use App\Models\AccountsReceivable;
use App\Models\AccountsReceivableCollection;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Finance\AccountsReceivableStatus;
use App\Support\Finance\BcvRate;
use App\Support\Purchases\PurchaseHistoryPaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registra el cobro (total o abono) de una cuenta por cobrar con su comprobante.
 *
 * Todo en una transacción con la cuenta bloqueada: se valida que siga «Por cobrar», que el monto no
 * pase del saldo y que la referencia no se haya usado ya con el mismo método. Baja el saldo en USD,
 * recalcula el saldo en Bs con la tasa BCV del día y, si el saldo llega a 0, la cuenta pasa a «Cobrado».
 */
final class AccountsReceivableCollectionRegistrar
{
    public const CURRENCY_USD = 'USD';

    public const CURRENCY_VES = 'VES';

    /** Diferencia en USD que se da por saldada (redondeos de la conversión desde Bs). */
    private const SETTLE_TOLERANCE_USD = 0.01;

    public function __construct(
        private readonly VenezuelaOfficialUsdVesRateClient $rateClient,
    ) {}

    public static function mayCollect(?User $user, AccountsReceivable $record): bool
    {
        if (! $user instanceof User || $record->status !== AccountsReceivableStatus::POR_COBRAR) {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        return $user->hasGerenciaRole()
            && in_array((int) $record->branch_id, $user->restrictedBranchIdsForQueries(), true);
    }

    /**
     * @param  array{
     *     collected_at: string|\DateTimeInterface,
     *     payment_method: string,
     *     payment_reference?: string|null,
     *     currency: string,
     *     amount: float|string,
     *     proof_path: mixed,
     *     notes?: string|null
     * }  $data
     */
    public function register(AccountsReceivable $record, array $data, User $actor): AccountsReceivableCollection
    {
        $method = (string) ($data['payment_method'] ?? '');
        if (! array_key_exists($method, PurchaseHistoryPaymentMethod::options())) {
            throw ValidationException::withMessages(['payment_method' => 'Elija el método de cobro.']);
        }

        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if (! in_array($currency, [self::CURRENCY_USD, self::CURRENCY_VES], true)) {
            throw ValidationException::withMessages(['currency' => 'Indique si el cliente pagó en USD o en Bs.']);
        }

        $amount = round((float) str_replace(',', '.', (string) ($data['amount'] ?? 0)), 2);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'El monto cobrado debe ser mayor que cero.']);
        }

        $proofPath = self::proofPath($data['proof_path'] ?? null);
        if ($proofPath === null) {
            throw ValidationException::withMessages(['proof_path' => 'Adjunte el comprobante o la notificación del pago.']);
        }

        $collectedAt = Carbon::parse($data['collected_at'] ?? now())->startOfDay();
        if ($collectedAt->isAfter(now()->endOfDay())) {
            throw ValidationException::withMessages(['collected_at' => 'La fecha del cobro no puede ser futura.']);
        }

        $reference = trim((string) ($data['payment_reference'] ?? ''));
        $reference = $reference === '' ? null : mb_substr($reference, 0, 255);
        $notes = trim((string) ($data['notes'] ?? ''));
        $actorLabel = (string) ($actor->email ?? $actor->name ?? 'usuario_'.$actor->getKey());

        $rate = $this->rateClient->rateForDate(now()->startOfDay());
        $rate = $rate !== null && $rate > 0 ? (float) $rate : null;

        if ($currency === self::CURRENCY_VES && $rate === null) {
            throw ValidationException::withMessages(['amount' => 'No hay tasa BCV del día para convertir el cobro en Bs. Regístrelo en USD o intente más tarde.']);
        }

        $collection = DB::transaction(function () use ($record, $method, $reference, $currency, $amount, $rate, $collectedAt, $proofPath, $notes, $actorLabel, $actor): AccountsReceivableCollection {
            /** @var AccountsReceivable|null $locked */
            $locked = AccountsReceivable::query()->whereKey($record->getKey())->lockForUpdate()->first();

            if (! $locked instanceof AccountsReceivable || ! self::mayCollect($actor, $locked)) {
                throw ValidationException::withMessages(['amount' => 'Esta cuenta ya no está «Por cobrar» o no tiene permiso para cobrarla.']);
            }

            if ($reference !== null && AccountsReceivableCollection::query()
                ->where('payment_method', $method)
                ->where('payment_reference', $reference)
                ->exists()) {
                throw ValidationException::withMessages(['payment_reference' => 'Esa referencia ya se registró en otro cobro con el mismo método. Revise que no esté cobrando dos veces.']);
            }

            $remaining = round(max(0.0, (float) $locked->remaining_principal_usd), 2);
            $amountUsd = $currency === self::CURRENCY_USD ? $amount : round($amount / $rate, 2);
            $amountVes = $currency === self::CURRENCY_VES ? $amount : ($rate !== null ? round($amount * $rate, 2) : null);

            if ($amountUsd > $remaining + self::SETTLE_TOLERANCE_USD) {
                throw ValidationException::withMessages(['amount' => 'El cobro ('.number_format($amountUsd, 2, ',', '.').' USD) pasa del saldo pendiente ('.number_format($remaining, 2, ',', '.').' USD).']);
            }

            $newRemaining = round(max(0.0, $remaining - $amountUsd), 2);
            $settled = $newRemaining <= self::SETTLE_TOLERANCE_USD;

            if ($settled) {
                $newRemaining = 0.0;
            }

            $collection = AccountsReceivableCollection::query()->create([
                'accounts_receivable_id' => $locked->getKey(),
                'collected_at' => $collectedAt->toDateString(),
                'payment_method' => $method,
                'payment_reference' => $reference,
                'currency' => $currency,
                'amount_usd' => $amountUsd,
                'amount_ves' => $amountVes,
                'bcv_rate' => $rate,
                'remaining_after_usd' => $newRemaining,
                'proof_path' => $proofPath,
                'notes' => $notes === '' ? null : mb_substr($notes, 0, 2000),
                'created_by' => $actorLabel,
            ]);

            $locked->forceFill([
                'status' => $settled ? AccountsReceivableStatus::COBRADO : AccountsReceivableStatus::POR_COBRAR,
                'paid_equivalent_usd' => round((float) $locked->paid_equivalent_usd + $amountUsd, 2),
                'remaining_principal_usd' => $newRemaining,
                'current_balance_ves' => $rate !== null ? round($newRemaining * $rate, 2) : $locked->current_balance_ves,
                'last_balance_recalculated_at' => now(),
                'notes' => trim((string) ($locked->notes ?? '')."\n".'['.now()->format('d/m/Y H:i').'] Cobro #'.$collection->getKey()
                    .' de '.number_format($amountUsd, 2, ',', '.').' USD'.($settled ? ' (saldada)' : '').' por '.$actorLabel),
                'updated_by' => $actorLabel,
            ])->save();

            return $collection;
        });

        $record->refresh();

        AuditLogger::record(
            event: 'accounts_receivable_collection_registered',
            description: 'CxC: se registró un cobro'.($record->status === AccountsReceivableStatus::COBRADO ? ' y la cuenta quedó «Cobrado».' : ' (abono).'),
            auditableType: AccountsReceivable::class,
            auditableId: (string) $record->getKey(),
            auditableLabel: $record->sale_number_snapshot,
            properties: [
                'collection_id' => $collection->getKey(),
                'amount_usd' => (float) $collection->amount_usd,
                'amount_ves' => $collection->amount_ves !== null ? (float) $collection->amount_ves : null,
                'currency' => $collection->currency,
                'bcv_rate' => $rate !== null ? BcvRate::format($rate) : null,
                'payment_method' => $collection->payment_method,
                'payment_reference' => $collection->payment_reference,
                'remaining_after_usd' => (float) $collection->remaining_after_usd,
                'status' => $record->status,
            ],
            user: $actor,
        );

        return $collection;
    }

    private static function proofPath(mixed $value): ?string
    {
        if (is_array($value)) {
            $first = reset($value);
            $value = is_string($first) ? $first : null;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, 512);
    }
}
