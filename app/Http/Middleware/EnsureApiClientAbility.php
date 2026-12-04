<?php

namespace App\Http\Middleware;

use App\Enums\ApiClientAbility;
use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige que el cliente API autenticado por {@see AuthenticateApiClient} tenga el permiso indicado.
 * Uso: `->middleware(['api.client', 'api.ability:inventario-mene-grande'])`. Con varios permisos
 * (`api.ability:a,b`) basta con tener uno.
 */
class EnsureApiClientAbility
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $apiClient = $request->attributes->get('apiClient');
        $allowed = false;

        foreach ($abilities as $ability) {
            $required = ApiClientAbility::tryFrom($ability);

            if ($required !== null && $apiClient instanceof ApiClient && $apiClient->hasAbility($required)) {
                $allowed = true;

                break;
            }
        }

        if (! $allowed) {
            return response()->json([
                'message' => 'Este cliente API no tiene permiso para este recurso.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
