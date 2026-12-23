@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\WhatsappConversationEvent> $events */
    $dot = [
        'success' => 'bg-emerald-500',
        'danger' => 'bg-red-500',
        'warning' => 'bg-amber-500',
        'info' => 'bg-sky-500',
        'primary' => 'bg-teal-500',
        'gray' => 'bg-gray-400',
    ];
@endphp

@if ($events->isEmpty())
    <p class="py-6 text-center text-sm text-gray-500 dark:text-gray-400">
        Todavía no hay movimientos registrados para este caso.
    </p>
@else
    <ol class="relative ms-2 border-s border-gray-200 dark:border-white/10">
        @foreach ($events as $event)
            <li class="ms-5 pb-4 last:pb-0" wire:key="wa-history-{{ $event->id }}">
                <span class="absolute -start-1.5 mt-1.5 h-3 w-3 rounded-full ring-4 ring-white dark:ring-gray-900 {{ $dot[$event->event->color()] ?? 'bg-gray-400' }}"></span>
                <div class="flex flex-wrap items-baseline gap-x-2">
                    <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $event->event->label() }}</span>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ $event->created_at->format('d/m/Y h:i:s A') }}</span>
                </div>
                <p class="text-sm text-gray-700 dark:text-gray-300">
                    {{ $event->user?->name ?? 'Sistema' }}
                    @if ($event->targetUser)
                        → {{ $event->targetUser->name }}
                    @endif
                    <span class="text-xs text-gray-500 dark:text-gray-400">· {{ $event->sourceLabel() }}</span>
                </p>
                @if (filled($event->reason))
                    <p class="mt-1 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ $event->reason }}</p>
                @endif
            </li>
        @endforeach
    </ol>
@endif
