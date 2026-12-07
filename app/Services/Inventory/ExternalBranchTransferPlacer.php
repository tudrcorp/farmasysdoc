<?php

namespace App\Services\Inventory;

use App\Enums\ProductTransferStatus;
use App\Models\Branch;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductTransfer;
use App\Models\ProductTransferItem;
use App\Support\ProductTransfers\NotifyAdministratorsOnManagerTransferRequested;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Crea en «Pendiente» un traslado entre dos sucursales TDG solicitado desde IntegraCorp.
 *
 * - Origen y destino llegan ya validados contra las sucursales visibles de la clave
 *   ({@see \App\Support\Inventory\ApiClientBranches}).
 * - Idempotente por número de IntegraCorp (`external_reference`): reenviar devuelve el mismo traslado.
 * - Solo se crea si el origen tiene disponible (existencia − reservado) para cada línea, salvo que el
 *   inventario permita negativo. Al completarlo, Farmadoc vuelve a validar el stock.
 * - Lo aprueban gerentes y administradores con el flujo normal (En proceso → Completado); cancelarlo
 *   es rechazarlo. Se avisa por WhatsApp a los administradores, como cualquier traslado nuevo.
 */
final class ExternalBranchTransferPlacer
{
    public function __construct(private readonly NotifyAdministratorsOnManagerTransferRequested $notifier) {}

    /**
     * @param  array{transfer_number: string, requested_by: string, notes?: string|null, items: list<array{product_id: int, quantity: int}>}  $data
     * @return array{transfer: ProductTransfer, duplicate: bool}
     */
    public function place(array $data, Branch $origin, Branch $destination, string $actor): array
    {
        $existing = $this->existing($data['transfer_number']);

        if ($existing !== null) {
            return $this->duplicateOf($existing, $origin, $destination);
        }

        if ((int) $origin->getKey() === (int) $destination->getKey()) {
            throw new HttpException(422, 'La sucursal destino debe ser distinta a la de origen.');
        }

        $items = [];

        foreach ($data['items'] as $item) {
            $items[(int) $item['product_id']] = (int) $item['quantity'];
        }

        $requestedBy = mb_substr(trim($data['requested_by']), 0, 200);
        $notes = trim((string) ($data['notes'] ?? ''));
        $label = mb_substr('IntegraCorp · '.$requestedBy, 0, 255);

        try {
            $transfer = DB::transaction(function () use ($data, $origin, $destination, $items, $requestedBy, $notes, $label, $actor): ProductTransfer {
                $this->assertStock((int) $origin->getKey(), $items);

                $transfer = ProductTransfer::query()->create([
                    'code' => 'PENDING-'.str_replace('-', '', (string) Str::uuid()),
                    'from_branch_id' => $origin->getKey(),
                    'to_branch_id' => $destination->getKey(),
                    'status' => ProductTransferStatus::Pending,
                    'transfer_type' => 'internal',
                    'external_reference' => $data['transfer_number'],
                    'external_requested_by' => $requestedBy,
                    'delivery_recipient_name' => $destination->name,
                    'delivery_address' => filled($destination->address) ? mb_substr((string) $destination->address, 0, 255) : null,
                    'delivery_notes' => mb_substr('Traslado IntegraCorp '.$data['transfer_number'].' solicitado por '.$requestedBy.'.'
                        .($notes !== '' ? ' Motivo: '.$notes : ''), 0, 2000),
                    'created_by' => $label,
                    'updated_by' => $label,
                ]);

                foreach ($items as $productId => $quantity) {
                    ProductTransferItem::query()->create([
                        'product_transfer_id' => $transfer->getKey(),
                        'product_id' => $productId,
                        'quantity' => $quantity,
                    ]);
                }

                $transfer->forceFill(['code' => ProductTransfer::automaticCodeForId((int) $transfer->getKey())])->save();

                Log::info('Farmadoc: traslado entre sucursales solicitado desde IntegraCorp', [
                    'transfer_id' => $transfer->getKey(),
                    'external_reference' => $data['transfer_number'],
                    'from_branch_id' => $origin->getKey(),
                    'to_branch_id' => $destination->getKey(),
                    'api' => $actor,
                ]);

                return $transfer;
            });
        } catch (QueryException $exception) {
            // Dos envíos del mismo número a la vez: el segundo choca con el índice único y devuelve el primero.
            $existing = $this->existing($data['transfer_number']);

            if ($existing === null) {
                throw $exception;
            }

            return $this->duplicateOf($existing, $origin, $destination);
        }

        try {
            $this->notifier->notify($transfer->fresh(['items.product', 'fromBranch', 'toBranch']) ?? $transfer, null, $requestedBy);
        } catch (Throwable $exception) {
            Log::warning('No se pudo enviar WhatsApp del traslado solicitado por IntegraCorp', [
                'transfer_id' => $transfer->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }

        return ['transfer' => $transfer, 'duplicate' => false];
    }

    /**
     * @param  array<int, int>  $items  product_id → cantidad
     *
     * @throws HttpException 422 si algún producto no tiene disponible suficiente en el origen
     */
    private function assertStock(int $originId, array $items): void
    {
        $inventories = Inventory::query()
            ->where('branch_id', $originId)
            ->whereIn('product_id', array_keys($items))
            ->lockForUpdate()
            ->get(['id', 'product_id', 'quantity', 'reserved_quantity', 'allow_negative_stock'])
            ->keyBy('product_id');

        $names = Product::query()->whereKey(array_keys($items))->pluck('name', 'id');
        $errors = [];

        foreach ($items as $productId => $quantity) {
            $inventory = $inventories->get($productId);
            $name = (string) ($names[$productId] ?? 'Producto #'.$productId);

            if (! $inventory instanceof Inventory) {
                $errors[] = $name.': no tiene inventario en la sucursal de origen';

                continue;
            }

            if ($inventory->allow_negative_stock) {
                continue;
            }

            $available = (float) $inventory->quantity - (float) $inventory->reserved_quantity;

            if ($available + 0.0001 < $quantity) {
                $errors[] = $name.': pide '.$quantity.', disponible '.rtrim(rtrim(number_format(max(0.0, $available), 3, ',', '.'), '0'), ',');
            }
        }

        if ($errors !== []) {
            throw new HttpException(422, 'No hay suficiente disponible en origen. '.implode('; ', array_slice($errors, 0, 10)).(count($errors) > 10 ? '; y '.(count($errors) - 10).' más' : '').'.');
        }
    }

    private function existing(string $number): ?ProductTransfer
    {
        return ProductTransfer::query()->where('external_reference', $number)->first();
    }

    /**
     * @return array{transfer: ProductTransfer, duplicate: bool}
     */
    private function duplicateOf(ProductTransfer $transfer, Branch $origin, Branch $destination): array
    {
        if ($transfer->order_id !== null
            || (int) $transfer->from_branch_id !== (int) $origin->getKey()
            || (int) $transfer->to_branch_id !== (int) $destination->getKey()) {
            throw new HttpException(409, 'Ya existe un traslado con ese número para otras sucursales.');
        }

        return ['transfer' => $transfer, 'duplicate' => true];
    }
}
