<?php

namespace App\Services\Inventory;

use App\Enums\ProductTransferStatus;
use App\Models\Branch;
use App\Models\Order;
use App\Models\ProductTransfer;
use App\Models\ProductTransferItem;
use App\Models\User;
use App\Support\Orders\MeneGrandeOrderFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Arma el traslado Las Delicias → sucursal del pedido (la que eligió IntegraCorp) de un Pedido de Medicamentos, directo desde su orden
 * de servicio. Solo viaja lo disponible: cada línea dice si va completa, parcial, sin existencia o si
 * el producto no existe / está inactivo.
 */
final class MeneGrandeTransferBuilder
{
    public const LINE_OK = 'completo';

    public const LINE_PARTIAL = 'parcial';

    public const LINE_NO_STOCK = 'sin-existencia';

    public const LINE_MISSING = 'no-existe';

    /**
     * @return list<array{product_id: int, name: string, code: string, ordered: float, available: float, to_transfer: float, status: string}>
     */
    public function preview(Order $order): array
    {
        $order->loadMissing('items.product');
        $origin = MeneGrandeOrderFlow::origin();
        $available = MeneGrandeOrderFlow::availableAt($origin, $order->items->pluck('product_id')->map(fn ($id): int => (int) $id)->all());
        $lines = [];

        foreach ($order->items as $item) {
            $productId = (int) $item->product_id;
            $product = $item->product;

            if (isset($lines[$productId])) {
                $lines[$productId]['ordered'] = round($lines[$productId]['ordered'] + (float) $item->quantity, 3);

                continue;
            }

            $lines[$productId] = [
                'product_id' => $productId,
                'name' => filled($item->product_name_snapshot) ? (string) $item->product_name_snapshot : (string) ($product?->name ?? 'Producto #'.$productId),
                'code' => filled($product?->barcode) ? (string) $product->barcode : '000'.$productId,
                'ordered' => round((float) $item->quantity, 3),
                'available' => ($product !== null && $product->is_active) ? ($available[$productId] ?? 0.0) : 0.0,
                'missing' => $product === null || ! $product->is_active,
            ];
        }

        return array_values(array_map(function (array $line): array {
            $toTransfer = $line['missing'] ? 0.0 : round(min($line['ordered'], $line['available']), 3);

            return [
                'product_id' => $line['product_id'],
                'name' => $line['name'],
                'code' => $line['code'],
                'ordered' => $line['ordered'],
                'available' => $line['available'],
                'to_transfer' => $toTransfer,
                'status' => match (true) {
                    $line['missing'] => self::LINE_MISSING,
                    $toTransfer <= 0 => self::LINE_NO_STOCK,
                    $toTransfer + 0.0001 < $line['ordered'] => self::LINE_PARTIAL,
                    default => self::LINE_OK,
                },
            ];
        }, $lines));
    }

    public static function lineLabel(string $status): string
    {
        return match ($status) {
            self::LINE_OK => 'Completo',
            self::LINE_PARTIAL => 'Parcial',
            self::LINE_NO_STOCK => 'Sin existencia',
            self::LINE_MISSING => 'No existe o inactivo',
            default => $status,
        };
    }

    public static function canBuild(?User $user): bool
    {
        return $user instanceof User
            && ($user->isAdministrator() || $user->canAccessFarmaadminMenuKey('product_transfers'));
    }

    /**
     * @throws ValidationException
     */
    public function create(Order $order, User $user): ProductTransfer
    {
        if (! self::canBuild($user)) {
            throw ValidationException::withMessages(['transfer' => 'No tiene permiso para crear traslados.']);
        }

        $origin = MeneGrandeOrderFlow::origin();
        $destination = MeneGrandeOrderFlow::destinationFor($order);

        if (! $origin instanceof Branch) {
            throw ValidationException::withMessages(['transfer' => 'No se encontró la sucursal Las Delicias activa.']);
        }

        if (! $destination instanceof Branch) {
            throw ValidationException::withMessages(['transfer' => 'La sucursal destino del pedido no existe o está inactiva.']);
        }

        if ((int) $origin->getKey() === (int) $destination->getKey()) {
            throw ValidationException::withMessages(['transfer' => 'El destino del pedido es la misma sucursal de origen; no se puede trasladar.']);
        }

        $actor = filled($user->email) ? (string) $user->email : (string) ($user->name ?? 'usuario');

        return DB::transaction(function () use ($order, $origin, $destination, $actor): ProductTransfer {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! MeneGrandeOrderFlow::isMeneGrandeOrder($locked)) {
                throw ValidationException::withMessages(['transfer' => 'Este pedido no es un pedido de medicamentos de IntegraCorp.']);
            }

            if ((int) $locked->branch_id !== (int) $destination->getKey()) {
                throw ValidationException::withMessages(['transfer' => 'El destino del pedido cambió. Recargue la página.']);
            }

            if (MeneGrandeOrderFlow::hasActiveTransfer($locked)) {
                throw ValidationException::withMessages(['transfer' => 'Este pedido ya tiene un traslado. Ábralo desde «Ver traslado».']);
            }

            $lines = array_values(array_filter($this->preview($locked), fn (array $line): bool => $line['to_transfer'] > 0));

            if ($lines === []) {
                throw ValidationException::withMessages(['transfer' => 'Ningún producto del pedido tiene existencia en Las Delicias. No se creó el traslado.']);
            }

            $transfer = ProductTransfer::query()->create([
                'code' => 'PENDING-'.str_replace('-', '', (string) Str::uuid()),
                'from_branch_id' => $origin->getKey(),
                'to_branch_id' => $destination->getKey(),
                'status' => ProductTransferStatus::Pending,
                'transfer_type' => 'internal',
                'order_id' => $locked->getKey(),
                'delivery_recipient_name' => $destination->name,
                'delivery_address' => filled($destination->address) ? mb_substr((string) $destination->address, 0, 255) : null,
                'delivery_notes' => 'Pedido IntegraCorp '.$locked->order_number,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            foreach ($lines as $line) {
                ProductTransferItem::query()->create([
                    'product_transfer_id' => $transfer->getKey(),
                    'product_id' => $line['product_id'],
                    'quantity' => $line['to_transfer'],
                ]);
            }

            $transfer->forceFill(['code' => ProductTransfer::automaticCodeForId((int) $transfer->getKey())])->save();

            return $transfer;
        });
    }
}
