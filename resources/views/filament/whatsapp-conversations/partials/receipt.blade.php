@php
    use App\Models\WhatsappMessage;

    /**
     * Estado de un mensaje saliente: enviando, no se envió, un check (enviado),
     * doble check gris (entregado) o doble check azul (leído).
     *
     * @var WhatsappMessage $message
     * @var string|null $size Clases de tamaño del ícono.
     */
    $state = $message->receiptState();
    $size ??= 'h-4 w-4';
    $readAt = $message->read_at?->timezone('America/Caracas');
    $deliveredAt = $message->delivered_at?->timezone('America/Caracas');
    $label = match ($state) {
        WhatsappMessage::RECEIPT_PENDING => 'Enviando…',
        WhatsappMessage::RECEIPT_FAILED => 'No se envió',
        WhatsappMessage::RECEIPT_READ => 'Leído'.($readAt ? ' a las '.$readAt->format('h:i a') : ''),
        WhatsappMessage::RECEIPT_DELIVERED => 'Entregado'.($deliveredAt ? ' a las '.$deliveredAt->format('h:i a') : '').' · aún sin leer',
        default => 'Enviado · todavía no llega al teléfono del cliente',
    };
@endphp

<span class="inline-flex shrink-0 items-center" title="{{ $label }}">
    <span class="sr-only">{{ $label }}</span>
    @if ($state === WhatsappMessage::RECEIPT_PENDING)
        <x-filament::icon icon="heroicon-m-clock" class="{{ $size }} text-gray-500 dark:text-gray-400" />
    @elseif ($state === WhatsappMessage::RECEIPT_FAILED)
        <x-filament::icon icon="heroicon-m-exclamation-circle" class="{{ $size }} text-red-600 dark:text-red-400" />
    @elseif ($state === WhatsappMessage::RECEIPT_SENT)
        <svg class="{{ $size }} text-gray-500 dark:text-gray-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"></path></svg>
    @else
        <svg @class([$size, 'text-sky-500 dark:text-sky-400' => $state === WhatsappMessage::RECEIPT_READ, 'text-gray-500 dark:text-gray-400' => $state !== WhatsappMessage::RECEIPT_READ]) viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m1.5 12.5 4.5 4.5L15.5 7.5"></path><path d="m11 16 1 1L21.5 7.5"></path></svg>
    @endif
</span>
