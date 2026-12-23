<?php

namespace App\Http\Controllers\WhatsappAgent;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsappRecordDocument;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Abre un documento del expediente (disco privado). Exige sesión, permiso del expediente y un enlace
 * firmado de pocos minutos; cada consulta queda en Auditoría y trazas (una vez cada 10 min por persona).
 */
class WhatsappRecordDocumentController extends Controller
{
    /**
     * Lo único que se abre dentro del navegador; cualquier otro tipo se descarga (nunca se interpreta HTML o SVG
     * que haya mandado un cliente en el dominio del panel).
     *
     * @var list<string>
     */
    private const INLINE = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function __invoke(Request $request, WhatsappRecordDocument $document, WhatsappCustomerRecords $records): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->canAccessFarmaadminMenuKey(WhatsappCustomerRecords::MENU_KEY), 403);

        $disk = Storage::disk($document->disk ?: 'local');
        $path = (string) $document->path;

        abort_if($path === '' || ! $disk->exists($path), 404);

        try {
            if (Cache::add('wa-record-doc-view:'.$user->getKey().':'.$document->getKey(), 1, now()->addMinutes(10))) {
                $records->recordView($document, $user);
            }
        } catch (Throwable) {
            $records->recordView($document, $user);
        }

        $name = $document->original_name ?: ($document->type->shortLabel().'-'.$document->getKey().'.'.pathinfo($path, PATHINFO_EXTENSION));
        $mime = (string) ($document->mime ?: 'application/octet-stream');
        $inline = in_array($mime, self::INLINE, true);

        return $disk->response($path, $name, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }
}
