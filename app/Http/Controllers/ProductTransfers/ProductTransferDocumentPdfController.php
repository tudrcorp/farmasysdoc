<?php

namespace App\Http\Controllers\ProductTransfers;

use App\Filament\Resources\ProductTransfers\ProductTransferResource;
use App\Http\Controllers\Controller;
use App\Models\ProductTransfer;
use App\Models\ProductTransferDocument;
use App\Services\Inventory\MeneGrandeTransferDocumentPdfFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nota de entrega o de recibido de un traslado de MENE GRANDE. La ve quien puede ver el traslado.
 */
final class ProductTransferDocumentPdfController extends Controller
{
    public function __invoke(ProductTransferDocument $document, MeneGrandeTransferDocumentPdfFactory $factory): Response
    {
        $transfer = $document->transfer;

        abort_unless($transfer instanceof ProductTransfer && ProductTransferResource::canView($transfer), 403);

        return $factory->download($document);
    }
}
