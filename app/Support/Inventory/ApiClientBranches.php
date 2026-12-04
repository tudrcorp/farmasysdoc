<?php

namespace App\Support\Inventory;

use App\Models\ApiClient;
use App\Models\Branch;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Sucursales que una clave del API puede ver en Inventario TDG y Pedido de Medicamentos. Las marca
 * el administrador en la clave ({@see ApiClient::$allowed_branch_ids}); sin marcar no ve ninguna.
 *
 * - Solo cuentan las sucursales activas.
 * - Para pedir, la sucursal de origen (Las Delicias) no puede ser destino: no se traslada a sí misma.
 * - Si el sistema externo no indica sucursal y la clave tiene una sola posible, se usa esa (compatibilidad
 *   con las integraciones que nacieron solo para MENE GRANDE).
 */
final class ApiClientBranches
{
    public static function client(Request $request): ?ApiClient
    {
        $client = $request->attributes->get('apiClient');

        return $client instanceof ApiClient ? $client : null;
    }

    /**
     * @return Collection<int, Branch>
     */
    public static function visible(ApiClient $client): Collection
    {
        $ids = $client->allowedBranchIds();

        if ($ids === []) {
            return new Collection;
        }

        return Branch::query()
            ->whereKey($ids)
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'city', 'state', 'address']);
    }

    /**
     * Sucursales visibles a las que se puede pedir (todas menos el origen del traslado).
     *
     * @return Collection<int, Branch>
     */
    public static function destinations(ApiClient $client): Collection
    {
        $originId = LasDeliciasBranch::resolve()?->getKey();

        return self::visible($client)
            ->reject(fn (Branch $branch): bool => $originId !== null && (int) $branch->getKey() === (int) $originId)
            ->values();
    }

    /**
     * Sucursal pedida por el sistema externo, validada contra lo que la clave puede ver.
     *
     * @return array{branch: Branch|null, status: int, message: string|null}
     */
    public static function resolve(ApiClient $client, mixed $branchId, bool $forOrders): array
    {
        if ($branchId === null || $branchId === '') {
            $candidates = $forOrders ? self::destinations($client) : self::visible($client);

            return match ($candidates->count()) {
                0 => self::fail(403, 'Esta clave del API no tiene sucursales visibles. Pida al administrador de Farmadoc que las marque en la clave.'),
                1 => ['branch' => $candidates->first(), 'status' => 200, 'message' => null],
                default => self::fail(422, 'Indique la sucursal (branch_id): esta clave puede ver varias.'),
            };
        }

        if (! (is_int($branchId) || (is_string($branchId) && preg_match('/^[1-9]\d{0,9}$/', $branchId) === 1)) || (int) $branchId < 1) {
            return self::fail(422, 'La sucursal indicada no es válida.');
        }

        $branchId = (int) $branchId;

        if (! $client->canSeeBranch($branchId)) {
            return self::fail(403, 'Esta clave del API no tiene acceso a esa sucursal.');
        }

        $branch = Branch::query()->whereKey($branchId)->where('is_active', true)->first(['id', 'code', 'name', 'city', 'state', 'address']);

        if (! $branch instanceof Branch) {
            return self::fail(404, 'La sucursal no existe o está inactiva en Farmadoc.');
        }

        if ($forOrders) {
            $origin = LasDeliciasBranch::resolve();

            if (! $origin instanceof Branch) {
                return self::fail(409, 'No hay una sucursal Las Delicias activa en Farmadoc para surtir el pedido.');
            }

            if ((int) $origin->getKey() === $branchId) {
                return self::fail(422, 'No se puede pedir para '.$origin->name.': es la sucursal desde donde sale la mercancía.');
            }
        }

        return ['branch' => $branch, 'status' => 200, 'message' => null];
    }

    /**
     * @return array{branch: null, status: int, message: string}
     */
    private static function fail(int $status, string $message): array
    {
        return ['branch' => null, 'status' => $status, 'message' => $message];
    }
}
