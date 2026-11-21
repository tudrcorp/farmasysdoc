<?php

namespace App\Services\Finance;

use App\Models\AccountsReceivable;
use App\Support\Filament\BranchAuthScope;
use App\Support\Finance\AccountsReceivableStatus;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountsReceivableRangeReport
{
    /**
     * @return list<string>
     */
    public static function headings(): array
    {
        return [
            'Estado',
            'Nº venta',
            'Sucursal',
            'Cliente',
            'Documento',
            'Emisión',
            'Vencimiento',
            'Total venta USD',
            'Abonado USD',
            'Saldo USD',
            'Saldo actual Bs',
        ];
    }

    public function query(CarbonInterface $from, CarbonInterface $until): Builder
    {
        return BranchAuthScope::apply(AccountsReceivable::query())
            ->with('branch:id,name')
            ->whereDate('issued_at', '>=', $from->toDateString())
            ->whereDate('issued_at', '<=', $until->toDateString())
            ->orderBy('issued_at')
            ->orderBy('id');
    }

    public function download(string $format, CarbonInterface $from, CarbonInterface $until): StreamedResponse
    {
        $filename = 'cuentas-por-cobrar-'.$from->format('Y-m-d').'-'.$until->format('Y-m-d');

        return match ($format) {
            'pdf' => $this->pdf($filename, $from, $until),
            'csv' => $this->csv($filename, $from, $until),
            default => $this->excel($filename, $from, $until),
        };
    }

    private function excel(string $filename, CarbonInterface $from, CarbonInterface $until): StreamedResponse
    {
        $query = $this->query($from, $until);

        return response()->streamDownload(function () use ($query): void {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(self::headings(), (new Style)->setFontBold()));

            $query->chunk(200, function ($records) use ($writer): void {
                foreach ($records as $record) {
                    if ($record instanceof AccountsReceivable) {
                        $writer->addRow(Row::fromValues($this->values($record)));
                    }
                }
            });

            $writer->close();
        }, $filename.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function csv(string $filename, CarbonInterface $from, CarbonInterface $until): StreamedResponse
    {
        $query = $this->query($from, $until);

        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, self::headings(), ';');

            $query->chunk(200, function ($records) use ($handle): void {
                foreach ($records as $record) {
                    if ($record instanceof AccountsReceivable) {
                        fputcsv($handle, $this->values($record), ';');
                    }
                }
            });

            fclose($handle);
        }, $filename.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function pdf(string $filename, CarbonInterface $from, CarbonInterface $until): StreamedResponse
    {
        $records = $this->query($from, $until)->get();
        $rows = $records
            ->map(fn (AccountsReceivable $record): array => $this->values($record))
            ->all();

        $pdf = Pdf::loadView('pdf.accounts-receivable-range-report', [
            'headings' => self::headings(),
            'rows' => $rows,
            'from' => $from,
            'until' => $until,
            'generatedAt' => now()->timezone(config('app.timezone'))->format('d/m/Y h:i a'),
            'totals' => [
                'sale' => round((float) $records->sum('sale_total_usd'), 2),
                'paid' => round((float) $records->sum('paid_equivalent_usd'), 2),
                'balance' => round((float) $records->sum('remaining_principal_usd'), 2),
                'ves' => round((float) $records->sum('current_balance_ves'), 2),
            ],
        ])->setPaper('a4', 'landscape');

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, $filename.'.pdf', [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * @return list<string|float|null>
     */
    private function values(AccountsReceivable $record): array
    {
        return [
            AccountsReceivableStatus::label($record->status),
            $record->sale_number_snapshot,
            $record->branch?->name,
            $record->client_name_snapshot,
            $record->client_document_snapshot,
            $record->issued_at?->format('d/m/Y'),
            $record->due_at?->format('d/m/Y'),
            (float) $record->sale_total_usd,
            (float) $record->paid_equivalent_usd,
            (float) $record->remaining_principal_usd,
            (float) $record->current_balance_ves,
        ];
    }
}
