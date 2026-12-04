<?php

namespace App\Services\Orders;

use App\Enums\ProductTransferStatus;
use App\Models\Order;
use App\Models\ProductTransfer;
use App\Services\Inventory\ProductTransferCompletionService;
use App\Support\Orders\MeneGrandeOrderFlow;
use App\Support\Orders\MeneGrandeOrderNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Lo que IntegraCorp decide sobre el traslado de un pedido de MENE GRANDE:
 *
 * - approve(): lo recibido es lo pedido → se completa el traslado y se mueve el inventario.
 * - reportDifference(): no coincide → el traslado sigue en proceso y farmasysdoc ve la nota.
 *
 * Las dos exigen la huella de las líneas que el analista de IntegraCorp vio: si el traslado cambió
 * entre medio, se rechaza (409) y IntegraCorp vuelve a mostrarlo. Aprobar dos veces no mueve el
 * inventario dos veces.
 */
final class MeneGrandeOrderApproval
{
    public function __construct(private readonly ProductTransferCompletionService $completion) {}

    /**
     * @return array{transfer: ProductTransfer, already: bool}
     */
    public function approve(Order $order, string $fingerprint, string $approvedBy, string $apiActor): array
    {
        $approvedBy = mb_substr(trim($approvedBy), 0, 200);
        $actor = mb_substr($apiActor.' · '.$approvedBy, 0, 255);

        $result = DB::transaction(function () use ($order, $fingerprint, $approvedBy, $actor): array {
            $transfer = $this->lockedTransfer($order);

            if ($transfer->status === ProductTransferStatus::Completed) {
                if ($transfer->partner_approved_fingerprint !== null && hash_equals($transfer->partner_approved_fingerprint, $fingerprint)) {
                    return ['transfer' => $transfer, 'already' => true];
                }

                throw new HttpException(409, 'El traslado ya fue completado.');
            }

            $this->assertReviewable($transfer, $fingerprint);

            $transfer->forceFill([
                'partner_approved_at' => now(),
                'partner_approved_by' => $approvedBy,
                'partner_approved_fingerprint' => $fingerprint,
                'partner_review_status' => null,
                'updated_by' => $actor,
            ])->save();

            try {
                $this->completion->completeApprovedByPartner($transfer, $actor);
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->first();

                throw new HttpException(409, is_string($message) ? $message : 'Farmadoc no pudo completar el traslado.');
            }

            return ['transfer' => $transfer->fresh() ?? $transfer, 'already' => false];
        });

        if (! $result['already']) {
            MeneGrandeOrderNotifier::approved($result['transfer'], $approvedBy);
        }

        return $result;
    }

    public function reportDifference(Order $order, string $fingerprint, string $note, string $reportedBy): ProductTransfer
    {
        $note = trim($note);
        $reportedBy = mb_substr(trim($reportedBy), 0, 200);

        $transfer = DB::transaction(function () use ($order, $fingerprint, $note, $reportedBy): ProductTransfer {
            $transfer = $this->lockedTransfer($order);
            $this->assertReviewable($transfer, $fingerprint);

            $transfer->forceFill([
                'partner_review_status' => MeneGrandeOrderFlow::REVIEW_DIFFERENCE,
                'partner_review_note' => mb_substr($note, 0, 1000),
                'partner_review_fingerprint' => $fingerprint,
                'partner_reviewed_at' => now(),
                'partner_reviewed_by' => $reportedBy,
            ])->save();

            return $transfer;
        });

        MeneGrandeOrderNotifier::differenceReported($transfer, $note);

        return $transfer;
    }

    private function lockedTransfer(Order $order): ProductTransfer
    {
        $current = MeneGrandeOrderFlow::currentTransfer($order);

        if (! $current instanceof ProductTransfer || $current->status === ProductTransferStatus::Cancelled) {
            throw new HttpException(409, 'El pedido todavía no tiene un traslado activo.');
        }

        return ProductTransfer::query()->whereKey($current->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertReviewable(ProductTransfer $transfer, string $fingerprint): void
    {
        if ($transfer->status !== ProductTransferStatus::InProgress) {
            throw new HttpException(409, 'El traslado no está «En proceso»: todavía no salió de Las Delicias.');
        }

        if (! hash_equals(MeneGrandeOrderFlow::fingerprint($transfer), $fingerprint)) {
            throw new HttpException(409, 'El traslado cambió en Farmadoc desde que lo revisó. Actualice el pedido y valídelo de nuevo.');
        }
    }
}
