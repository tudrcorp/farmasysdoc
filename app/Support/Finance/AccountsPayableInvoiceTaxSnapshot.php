<?php

namespace App\Support\Finance;

use App\Enums\PurchaseEntryCurrency;
use App\Models\AccountsPayable;
use App\Models\Purchase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * IVA y retención SENIAT de una CxP: prioriza Retenciones (purchase_books);
 * si no hay fila, resuelve la compra por purchase_id o Nº de factura y calcula desde purchases.
 */
final class AccountsPayableInvoiceTaxSnapshot
{
    /**
     * @var array<int|string, self>
     */
    private static array $memo = [];

    public function __construct(
        public readonly ?float $taxCausedVes,
        public readonly ?float $taxRetainedVes,
        public readonly ?float $retentionPercent,
        public readonly ?float $vatRatePercent,
        public readonly ?int $purchaseId,
        public readonly ?string $purchaseNumber,
        public readonly ?string $supplierInvoiceNumber,
        public readonly string $source,
    ) {}

    public static function empty(?string $supplierInvoiceNumber = null): self
    {
        return new self(
            taxCausedVes: null,
            taxRetainedVes: null,
            retentionPercent: null,
            vatRatePercent: null,
            purchaseId: null,
            purchaseNumber: null,
            supplierInvoiceNumber: $supplierInvoiceNumber,
            source: 'none',
        );
    }

    public static function for(AccountsPayable $record): self
    {
        $memoKey = $record->getKey() ?? spl_object_id($record);

        if (isset(self::$memo[$memoKey])) {
            return self::$memo[$memoKey];
        }

        $record->loadMissing(['purchase.purchaseBook', 'purchase.supplier']);

        $purchase = $record->purchase ?? self::findPurchaseByInvoiceNumber($record->supplier_invoice_number);

        if ($purchase === null) {
            return self::$memo[$memoKey] = self::empty($record->supplier_invoice_number);
        }

        $purchase->loadMissing(['purchaseBook', 'supplier']);

        $book = $purchase->purchaseBook;
        if ($book !== null) {
            $percent = $purchase->supplier?->seniat_retention_percent !== null
                ? (float) $purchase->supplier->seniat_retention_percent
                : ($book->seniat_retention_percent !== null ? (float) $book->seniat_retention_percent : null);
            $percent = VatRetentionAgentPolicy::effectivePercent($percent, $purchase->supplier_invoice_date);

            return self::$memo[$memoKey] = new self(
                taxCausedVes: (float) ($book->tax_caused_ves ?? 0),
                taxRetainedVes: (float) ($book->tax_retained_ves ?? 0),
                retentionPercent: $percent,
                vatRatePercent: $book->vat_rate_percent !== null ? (float) $book->vat_rate_percent : DefaultVatRate::percent(),
                purchaseId: (int) $purchase->getKey(),
                purchaseNumber: $purchase->purchase_number,
                supplierInvoiceNumber: $record->supplier_invoice_number ?: $purchase->supplier_invoice_number,
                source: 'purchase_book',
            );
        }

        $taxCausedVes = self::taxTotalToVes($purchase);
        $percent = VatRetentionAgentPolicy::effectivePercent(
            $purchase->supplier?->seniat_retention_percent !== null ? (float) $purchase->supplier->seniat_retention_percent : null,
            $purchase->supplier_invoice_date,
        );
        $taxRetainedVes = $percent !== null
            ? round($taxCausedVes * ($percent / 100), 2)
            : null;

        return self::$memo[$memoKey] = new self(
            taxCausedVes: $taxCausedVes,
            taxRetainedVes: $taxRetainedVes,
            retentionPercent: $percent,
            vatRatePercent: DefaultVatRate::percent(),
            purchaseId: (int) $purchase->getKey(),
            purchaseNumber: $purchase->purchase_number,
            supplierInvoiceNumber: $record->supplier_invoice_number ?: $purchase->supplier_invoice_number,
            source: 'purchase',
        );
    }

    public static function sumTaxCausedForQuery(Builder $query): float
    {
        return round(self::snapshotsForQuery($query)->sum(
            fn (self $snapshot): float => (float) ($snapshot->taxCausedVes ?? 0),
        ), 2);
    }

    public static function sumTaxRetainedForQuery(Builder $query): float
    {
        return round(self::snapshotsForQuery($query)->sum(
            fn (self $snapshot): float => (float) ($snapshot->taxRetainedVes ?? 0),
        ), 2);
    }

    /**
     * Total factura (Bs, tasa emisión) menos retención SENIAT.
     */
    public static function amountPayableVes(AccountsPayable $record): float
    {
        $retained = (float) (self::for($record)->taxRetainedVes ?? 0);

        return round((float) $record->purchase_total_ves_at_issue - $retained, 2);
    }

    /**
     * Monto que muestra «Total a pagar».
     *
     * Si el saldo guardado es el total de la factura, se ignora: ese valor se escribió al crear
     * la cuenta, antes de restar la retención. Un saldo distinto es el neto revaluado
     * (factura − retención) ÷ tasa de registro, en USD a 2 decimales, × tasa del día a 2 decimales, ya con abonos.
     */
    public static function listedAmountPayableVes(AccountsPayable $record): float
    {
        $netOutstanding = self::outstandingPayableVes($record);

        if (
            $record->status !== AccountsPayableStatus::POR_PAGAR
            || $record->last_balance_recalculated_at === null
            || $record->current_balance_ves === null
            || (float) $record->current_balance_ves <= 0
        ) {
            return $netOutstanding;
        }

        $current = round((float) $record->current_balance_ves, 2);
        $gross = round((float) $record->purchase_total_ves_at_issue, 2);

        if ($gross > 0 && abs($current - $gross) < 0.05 && $netOutstanding + 0.05 < $gross) {
            return $netOutstanding;
        }

        return $current;
    }

    public static function storesGrossInvoiceAsDailyBalance(AccountsPayable $record): bool
    {
        if (
            $record->status !== AccountsPayableStatus::POR_PAGAR
            || $record->current_balance_ves === null
            || (float) $record->current_balance_ves <= 0
        ) {
            return false;
        }

        $current = round((float) $record->current_balance_ves, 2);
        $gross = round((float) $record->purchase_total_ves_at_issue, 2);
        $netOutstanding = self::outstandingPayableVes($record);

        return $gross > 0 && abs($current - $gross) < 0.05 && $netOutstanding + 0.05 < $gross;
    }

    /**
     * Factura − retención, en proporción al principal USD que sigue pendiente.
     */
    public static function outstandingPayableVes(AccountsPayable $record): float
    {
        $net = self::amountPayableVes($record);
        $purchaseTotalUsd = (float) $record->purchase_total_usd;
        $remainingPrincipalUsd = (float) ($record->remaining_principal_usd ?? $purchaseTotalUsd);
        $ratio = $purchaseTotalUsd > 0.00001
            ? max(0.0, min(1.0, $remainingPrincipalUsd / $purchaseTotalUsd))
            : 1.0;

        return round($net * $ratio, 2);
    }

    public static function sumAmountPayableForQuery(Builder $query): float
    {
        return round($query->clone()
            ->reorder()
            ->with(['purchase.purchaseBook', 'purchase.supplier'])
            ->get()
            ->sum(fn (AccountsPayable $record): float => self::listedAmountPayableVes($record)), 2);
    }

    /**
     * Tasa BCV del día de registro/carga de la compra (Bs por USD).
     */
    public static function purchaseRegistrationBcvRate(AccountsPayable $record): ?float
    {
        $record->loadMissing(['purchase.purchaseBook']);

        $purchase = $record->purchase;

        if ($purchase !== null) {
            $officialRate = (float) ($purchase->official_usd_ves_rate ?? 0);
            if ($officialRate > 0) {
                return $officialRate;
            }

            $bookRate = (float) ($purchase->purchaseBook?->bcv_rate_at_invoice ?? 0);
            if ($bookRate > 0) {
                return $bookRate;
            }
        }

        $usdTotal = (float) $record->purchase_total_usd;

        if ($usdTotal > 0.00001) {
            $originalBalanceVes = (float) $record->original_balance_ves;
            if ($originalBalanceVes > 0) {
                return round($originalBalanceVes / $usdTotal, 8);
            }

            $vesAtIssue = (float) $record->purchase_total_ves_at_issue;
            if ($vesAtIssue > 0) {
                return round($vesAtIssue / $usdTotal, 8);
            }
        }

        return null;
    }

    /**
     * @return Collection<int, self>
     */
    private static function snapshotsForQuery(Builder $query): Collection
    {
        return $query->clone()
            ->reorder()
            ->with(['purchase.purchaseBook', 'purchase.supplier'])
            ->get()
            ->map(fn (AccountsPayable $record): self => self::for($record));
    }

    private static function findPurchaseByInvoiceNumber(mixed $invoiceNumber): ?Purchase
    {
        $invoiceNumber = trim((string) ($invoiceNumber ?? ''));

        if ($invoiceNumber === '') {
            return null;
        }

        return Purchase::query()
            ->with(['purchaseBook', 'supplier'])
            ->where('supplier_invoice_number', $invoiceNumber)
            ->holdingSupplierDocumentFirst()
            ->latest('id')
            ->first();
    }

    private static function taxTotalToVes(Purchase $purchase): float
    {
        if (round((float) $purchase->tax_total, 2) <= 0) {
            return 0.0;
        }

        $rate = (float) ($purchase->official_usd_ves_rate ?? 0);

        if ($purchase->entryCurrency() !== PurchaseEntryCurrency::VES && $rate <= 0) {
            return 0.0;
        }

        return PurchaseFiscalVesAmounts::fromPurchase($purchase, $rate)->taxCausedVes;
    }
}
