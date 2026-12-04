<?php

namespace App\Support\Orders;

use App\Enums\ProductTransferStatus;
use App\Models\Order;
use App\Models\ProductTransfer;
use App\Models\ProductTransferDocument;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Notas de un traslado que surte un pedido de IntegraCorp (MENE GRANDE):
 *
 * - Nota de entrega (NE-): se emite cuando el traslado pasa a «En proceso». Dice lo que sale de
 *   Las Delicias. Si el traslado vuelve a «Pendiente» o se cancela, se anula; al volver a «En
 *   proceso» se emite una nueva con otro número.
 * - Nota de recibido (NR-): se emite cuando IntegraCorp aprueba y el traslado queda «Completado».
 *
 * Cada nota guarda una foto fija de los datos: lo que dice no cambia después. Emitir dos veces es
 * inofensivo (devuelve la vigente). Se llama desde {@see ProductTransfer::booted()}, así que cubre
 * todos los caminos (panel, app de repartidores, aprobación por API).
 */
final class MeneGrandeTransferDocuments
{
    /**
     * Reacciona a un cambio de estado de un traslado ligado a un pedido.
     */
    public static function onStatusChanged(ProductTransfer $transfer, ?ProductTransferStatus $previous): void
    {
        if ($transfer->order_id === null) {
            return;
        }

        match ($transfer->status) {
            ProductTransferStatus::InProgress => self::issueDelivery($transfer),
            ProductTransferStatus::Completed => self::issueReceipt($transfer),
            ProductTransferStatus::Pending => $previous === ProductTransferStatus::InProgress
                ? self::voidDelivery($transfer, 'El traslado volvió a «Pendiente» para corregirlo.')
                : null,
            ProductTransferStatus::Cancelled => self::voidDelivery($transfer, 'El traslado fue cancelado.'),
            default => null,
        };
    }

    /**
     * Emite lo que le falte a un traslado según su estado (pedidos anteriores a las notas).
     * Lo emitido así queda marcado como reconstruido.
     */
    public static function ensure(ProductTransfer $transfer): void
    {
        if ($transfer->order_id === null) {
            return;
        }

        if (in_array($transfer->status, [ProductTransferStatus::InProgress, ProductTransferStatus::Completed], true)
            && self::active($transfer, ProductTransferDocument::TYPE_DELIVERY) === null) {
            self::issueDelivery($transfer, reconstructed: true);
        }

        if ($transfer->status === ProductTransferStatus::Completed
            && self::active($transfer, ProductTransferDocument::TYPE_RECEIPT) === null) {
            self::issueReceipt($transfer, reconstructed: true);
        }
    }

    public static function issueDelivery(ProductTransfer $transfer, bool $reconstructed = false): ProductTransferDocument
    {
        return self::issue($transfer, ProductTransferDocument::TYPE_DELIVERY, $reconstructed, function (ProductTransfer $transfer, Order $order) use ($reconstructed): array {
            $issuedAt = $reconstructed ? ($transfer->in_progress_at ?? $transfer->completed_at ?? now()) : now();

            return [
                'issued_at' => $issuedAt,
                'issued_by' => $reconstructed ? ($transfer->deliveryUser?->name ?? 'Farmadoc') : self::actorName($transfer),
                'payload' => self::basePayload($transfer, $order, $issuedAt) + [
                    'delivery_person' => $transfer->deliveryUser?->name,
                ],
            ];
        });
    }

    public static function issueReceipt(ProductTransfer $transfer, bool $reconstructed = false): ProductTransferDocument
    {
        return self::issue($transfer, ProductTransferDocument::TYPE_RECEIPT, $reconstructed, function (ProductTransfer $transfer, Order $order) use ($reconstructed): array {
            $issuedAt = $reconstructed ? ($transfer->partner_approved_at ?? $transfer->completed_at ?? now()) : now();
            $delivery = self::active($transfer, ProductTransferDocument::TYPE_DELIVERY);
            $payload = self::basePayload($transfer, $order, $issuedAt);

            $payload['lines'] = array_map(fn (array $line): array => [...$line, 'received' => $line['sent']], $payload['lines']);
            $payload['totals']['received_units'] = $payload['totals']['sent_units'];

            return [
                'issued_at' => $issuedAt,
                'issued_by' => $transfer->partner_approved_by ?? 'IntegraCorp',
                'payload' => $payload + [
                    'approved_by' => $transfer->partner_approved_by,
                    'approved_at' => $transfer->partner_approved_at?->toIso8601String(),
                    'completed_at' => $transfer->completed_at?->toIso8601String(),
                    'delivery_number' => $delivery?->number,
                    'difference_note' => filled($transfer->partner_review_note) ? (string) $transfer->partner_review_note : null,
                    'difference_reported_by' => filled($transfer->partner_review_note) ? $transfer->partner_reviewed_by : null,
                    'difference_reported_at' => filled($transfer->partner_review_note) ? $transfer->partner_reviewed_at?->toIso8601String() : null,
                ],
            ];
        });
    }

    public static function voidDelivery(ProductTransfer $transfer, string $reason): void
    {
        $document = self::active($transfer, ProductTransferDocument::TYPE_DELIVERY);

        if ($document === null) {
            return;
        }

        $document->forceFill([
            'status' => ProductTransferDocument::STATUS_VOID,
            'active_key' => null,
            'voided_at' => now(),
            'voided_by' => self::actorName($transfer),
            'void_reason' => mb_substr($reason, 0, 255),
        ])->save();
    }

    public static function active(ProductTransfer $transfer, string $type): ?ProductTransferDocument
    {
        return ProductTransferDocument::query()
            ->where('active_key', self::activeKey($transfer, $type))
            ->first();
    }

    /**
     * Notas para la API de IntegraCorp: todas, la vigente primero por tipo.
     *
     * @return list<array<string, mixed>>
     */
    public static function forApi(ProductTransfer $transfer): array
    {
        return ProductTransferDocument::query()
            ->where('product_transfer_id', $transfer->getKey())
            ->orderBy('id')
            ->get()
            ->map(fn (ProductTransferDocument $document): array => [
                'type' => $document->type,
                'number' => $document->number,
                'title' => $document->title(),
                'status' => $document->status,
                'issued_at' => $document->issued_at?->toIso8601String(),
                'issued_by' => $document->issued_by,
                'reconstructed' => $document->reconstructed,
                'voided_at' => $document->voided_at?->toIso8601String(),
                'void_reason' => $document->void_reason,
                'payload' => $document->payload,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  callable(ProductTransfer, Order): array{issued_at: CarbonInterface, issued_by: string|null, payload: array<string, mixed>}  $build
     */
    private static function issue(ProductTransfer $transfer, string $type, bool $reconstructed, callable $build): ProductTransferDocument
    {
        $existing = self::active($transfer, $type);

        if ($existing !== null) {
            return $existing;
        }

        $order = Order::query()->with(['items.product', 'serviceOrder'])->find($transfer->order_id);

        if (! $order instanceof Order) {
            throw new RuntimeException('El traslado '.$transfer->code.' apunta a un pedido que no existe.');
        }

        $transfer->loadMissing(['fromBranch', 'toBranch', 'deliveryUser']);
        $data = $build($transfer, $order);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use ($transfer, $type, $reconstructed, $data): ProductTransferDocument {
                    $sequence = (int) ProductTransferDocument::query()->where('type', $type)->lockForUpdate()->max('sequence') + 1;

                    return ProductTransferDocument::query()->create([
                        'product_transfer_id' => $transfer->getKey(),
                        'order_id' => $transfer->order_id,
                        'type' => $type,
                        'sequence' => $sequence,
                        'number' => ProductTransferDocument::prefixFor($type).str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
                        'status' => ProductTransferDocument::STATUS_ACTIVE,
                        'active_key' => self::activeKey($transfer, $type),
                        'issued_at' => $data['issued_at'],
                        'issued_by' => $data['issued_by'] !== null ? mb_substr($data['issued_by'], 0, 255) : null,
                        'reconstructed' => $reconstructed,
                        'payload' => $data['payload'],
                    ]);
                });
            } catch (UniqueConstraintViolationException $exception) {
                $existing = self::active($transfer, $type);

                if ($existing !== null) {
                    return $existing;
                }

                if ($attempt === 3) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException('No se pudo numerar la nota.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function basePayload(ProductTransfer $transfer, Order $order, CarbonInterface $issuedAt): array
    {
        $lines = array_map(fn (array $row): array => [
            'product_id' => $row['product_id'],
            'name' => $row['name'],
            'code' => $row['code'],
            'ordered' => $row['ordered'],
            'sent' => $row['transferred'],
            'status' => $row['status'],
        ], MeneGrandeOrderFlow::comparison($order, $transfer));

        return [
            'order_number' => $order->order_number,
            'service_order_number' => $order->serviceOrder?->service_order_number,
            'transfer_code' => $transfer->code,
            'origin' => $transfer->fromBranch?->name,
            'destination' => $transfer->toBranch?->name,
            'issued_at' => $issuedAt->toIso8601String(),
            'lines' => $lines,
            'totals' => [
                'lines' => count($lines),
                'ordered_units' => round(array_sum(array_column($lines, 'ordered')), 3),
                'sent_units' => round(array_sum(array_column($lines, 'sent')), 3),
                'incomplete_lines' => count(array_filter($lines, fn (array $line): bool => $line['status'] !== MeneGrandeOrderFlow::LINE_OK)),
            ],
        ];
    }

    private static function activeKey(ProductTransfer $transfer, string $type): string
    {
        return $transfer->getKey().':'.$type;
    }

    private static function actorName(ProductTransfer $transfer): ?string
    {
        $user = Auth::user();

        if ($user instanceof User) {
            return (string) ($user->name ?: $user->email);
        }

        return filled($transfer->updated_by) ? (string) $transfer->updated_by : null;
    }
}
