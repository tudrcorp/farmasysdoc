<?php

namespace App\Console\Commands;

use App\Enums\ProductTransferStatus;
use App\Models\ProductTransfer;
use App\Support\Orders\MeneGrandeTransferDocuments;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('mene-grande:issue-documents')]
#[Description('Emite las notas de entrega y de recibido que falten en los traslados de pedidos de MENE GRANDE (idempotente)')]
class IssueMeneGrandeTransferDocumentsCommand extends Command
{
    public function handle(): int
    {
        $checked = 0;
        $failed = 0;

        ProductTransfer::query()
            ->whereNotNull('order_id')
            ->whereIn('status', [ProductTransferStatus::InProgress->value, ProductTransferStatus::Completed->value])
            ->orderBy('id')
            ->each(function (ProductTransfer $transfer) use (&$checked, &$failed): void {
                try {
                    MeneGrandeTransferDocuments::ensure($transfer);
                    $checked++;
                } catch (Throwable $exception) {
                    $failed++;
                    report($exception);
                    $this->error('Traslado '.$transfer->code.': '.$exception->getMessage());
                }
            });

        $this->info('Traslados revisados: '.$checked.'. Con error: '.$failed.'.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
