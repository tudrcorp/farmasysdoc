<?php

namespace App\Services\Inventory;

use App\Models\ProductTransferDocument;
use App\Support\Fiscal\CompanyFiscalAddress;
use App\Support\Fiscal\VenezuelanRifFormatter;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDF de la nota de entrega o de recibido de un traslado de MENE GRANDE. Se arma solo con la foto
 * guardada en la nota, nunca con los datos actuales del traslado.
 */
final class MeneGrandeTransferDocumentPdfFactory
{
    /**
     * @return array<string, mixed>
     */
    public function viewData(ProductTransferDocument $document): array
    {
        $logoPath = public_path('images/logos/farmadoc-ligth.png');
        $rif = (string) config('fiscal.retention_agent.rif');
        $address = CompanyFiscalAddress::line();

        return [
            'type' => $document->type,
            'title' => $document->title(),
            'number' => $document->number,
            'status' => $document->status,
            'issued_at' => $document->issued_at?->toIso8601String(),
            'issued_by' => $document->issued_by,
            'voided_at' => $document->voided_at?->toIso8601String(),
            'void_reason' => $document->void_reason,
            'reconstructed' => $document->reconstructed,
            'p' => is_array($document->payload) ? $document->payload : [],
            'logo' => self::logoDataUri($logoPath),
            'accent' => '#0E949A',
            'company_name' => (string) config('fiscal.retention_agent.name'),
            'company_lines' => array_values(array_filter([
                $rif !== '' ? 'RIF '.VenezuelanRifFormatter::format($rif) : null,
                $address !== '' ? $address : null,
            ])),
            'generated_note' => null,
        ];
    }

    public function download(ProductTransferDocument $document): Response
    {
        $output = Pdf::loadView('pdf.mene-grande-transfer-document', $this->viewData($document))
            ->setPaper('letter', 'portrait')
            ->setOption('isFontSubsettingEnabled', true)
            ->output();

        return response($output, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$document->fileName().'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * El logo original pesa mucho (2600 px): se reduce para que el PDF no pase de 1 MB.
     */
    private static function logoDataUri(string $path): ?string
    {
        if (! is_readable($path)) {
            return null;
        }

        $raw = (string) file_get_contents($path);

        if (function_exists('imagecreatefromstring') && ($image = @imagecreatefromstring($raw)) !== false) {
            $scaled = imagescale($image, 520);

            if ($scaled !== false) {
                imagealphablending($scaled, false);
                imagesavealpha($scaled, true);
                ob_start();
                imagepng($scaled, null, 9);
                $raw = (string) ob_get_clean();
            }
        }

        return 'data:image/png;base64,'.base64_encode($raw);
    }
}
