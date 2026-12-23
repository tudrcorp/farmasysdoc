@php
    use App\Enums\WhatsappMessageAuthor;
    use App\Enums\WhatsappMessageType;
    use App\Models\WhatsappMessage;

    /**
     * @var WhatsappMessage $message
     * @var bool $startsGroup Primer mensaje de una racha del mismo autor.
     * @var string $agentName
     */
    $author = $message->author;
    $isCustomer = $author === WhatsappMessageAuthor::Customer;
    $isAgent = $author === WhatsappMessageAuthor::Agent;
    $isAnalyst = $author === WhatsappMessageAuthor::Analyst;
    $mediaUrl = $message->hasStoredMedia() ? route('whatsapp-agent.message-media', ['message' => $message]) : null;
    $time = $message->created_at?->timezone('America/Caracas');
    $status = $message->delivery_status;
    $isMe = $isAnalyst && (int) $message->sent_by_user_id === (int) auth()->id();
@endphp

@if ($author === WhatsappMessageAuthor::System)
    <div class="my-3 flex justify-center">
        <span class="inline-flex max-w-[90%] items-center gap-1.5 rounded-full border border-dashed border-gray-300 bg-white px-3 py-1 text-center text-xs text-gray-700 dark:border-white/15 dark:bg-white/5 dark:text-gray-300">
            <x-filament::icon :icon="($message->meta['event'] ?? null) === 'whatsapp_call' ? 'heroicon-m-phone' : 'heroicon-m-arrow-right'" class="h-3.5 w-3.5 shrink-0 text-gray-500" />
            <span>{{ $message->body }} · {{ $time?->format('h:i a') }}</span>
        </span>
    </div>
@else
    <div @class([
        'group/msg flex w-full flex-col',
        'items-start' => $isCustomer,
        'items-end' => ! $isCustomer,
        'mt-3' => $startsGroup,
        'mt-1' => ! $startsGroup,
    ])>
        @if ($startsGroup && ! $isCustomer)
            <div @class([
                'mb-1 flex items-center gap-1 px-1 text-[11.5px] font-semibold',
                'text-indigo-800 dark:text-indigo-300' => $isAgent,
                'text-teal-800 dark:text-teal-300' => ! $isAgent,
            ])>
                @if ($isAgent)
                    <x-filament::icon icon="heroicon-m-sparkles" class="h-3.5 w-3.5" />
                    {{ $agentName }}
                @else
                    {{ $isMe ? 'Tú' : ($message->sentBy?->name ?? 'Analista') }}
                @endif
            </div>
        @endif

        <div @class([
            'relative max-w-[85%] px-3 pt-2 pb-1.5 text-[14.5px] leading-snug sm:max-w-[70%]',
            'rounded-2xl' => ! $startsGroup,
            'rounded-2xl rounded-tl-md' => $startsGroup && $isCustomer,
            'rounded-2xl rounded-tr-md' => $startsGroup && ! $isCustomer,
            'bg-white text-gray-950 shadow-[0_1px_1px_rgba(17,24,39,0.06)] dark:bg-gray-800 dark:text-gray-100' => $isCustomer,
            'bg-indigo-50 text-indigo-950 dark:bg-indigo-500/15 dark:text-indigo-50' => $isAgent,
            'bg-teal-100 text-teal-950 dark:bg-teal-500/20 dark:text-teal-50' => $isAnalyst,
            'ring-1 ring-red-400' => $status === WhatsappMessage::STATUS_FAILED,
        ])>
            @if ($message->type === WhatsappMessageType::Image)
                @if ($mediaUrl)
                    <a href="{{ $mediaUrl }}" target="_blank" rel="noopener" class="-mx-1.5 -mt-0.5 mb-1.5 block overflow-hidden rounded-xl">
                        <img src="{{ $mediaUrl }}" alt="Imagen enviada por el cliente" class="max-h-72 w-full object-cover" loading="lazy" x-on:load="$dispatch('whatsapp-media-loaded')">
                    </a>
                @else
                    <div class="mb-1.5 flex h-32 w-56 items-center justify-center rounded-xl bg-gray-100 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        <x-filament::loading-indicator class="mr-2 h-4 w-4" /> Descargando imagen…
                    </div>
                @endif
                @if ($message->prescriptionReading)
                    @php $reading = $message->prescriptionReading; @endphp
                    <div class="-mx-1 mb-1.5 flex max-w-xs flex-col gap-0.5 rounded-xl bg-indigo-50 px-2.5 py-2 text-indigo-950 dark:bg-indigo-500/15 dark:text-indigo-100">
                        <span class="flex items-center gap-1 text-xs font-bold text-indigo-800 dark:text-indigo-300">
                            <x-filament::icon icon="heroicon-m-sparkles" class="h-3.5 w-3.5 shrink-0" />
                            Lectura de {{ $agentName }} · {{ $reading->image_kind?->label() ?? 'Récipe médico' }}
                        </span>
                        <span class="text-[13px] leading-snug">{{ $reading->summaryLine() }}</span>
                        @if ($reading->requires_analyst || $reading->has_controlled_substance)
                            <span class="mt-0.5 inline-flex items-center gap-1 text-xs font-semibold text-amber-800 dark:text-amber-300">
                                <x-filament::icon icon="heroicon-m-shield-exclamation" class="h-3.5 w-3.5 shrink-0" />
                                {{ $reading->has_controlled_substance ? 'Medicamento controlado: revisar firma y sello' : 'Revisar antes de vender' }}
                            </span>
                        @endif
                    </div>
                @endif
            @elseif ($message->type === WhatsappMessageType::Audio)
                @if ($mediaUrl)
                    <audio controls preload="none" src="{{ $mediaUrl }}" class="mb-1 h-10 w-64 max-w-full"></audio>
                @else
                    <div class="mb-1 text-xs text-gray-600 italic dark:text-gray-300">Descargando nota de voz…</div>
                @endif
                @if (filled($message->transcription))
                    <div class="mb-1 border-t border-gray-950/5 pt-1.5 text-[13px] text-gray-700 dark:border-white/10 dark:text-gray-300">
                        <span class="font-semibold">Transcripción:</span> «{{ $message->transcription }}»
                    </div>
                @endif
            @elseif ($message->type === WhatsappMessageType::Location && $message->latitude !== null)
                <a href="https://www.google.com/maps?q={{ $message->latitude }},{{ $message->longitude }}" target="_blank" rel="noopener"
                   class="-mx-1 mb-1.5 flex min-w-[220px] items-center gap-2.5 rounded-xl bg-gray-50 px-2.5 py-2 ring-1 ring-gray-950/5 hover:bg-gray-100 dark:bg-white/5 dark:ring-white/10 dark:hover:bg-white/10">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-red-50 text-red-600 dark:bg-red-500/15 dark:text-red-300">
                        <x-filament::icon icon="heroicon-m-map-pin" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-[13.5px] font-semibold">Ubicación compartida</span>
                        <span class="block text-xs text-teal-800 dark:text-teal-300">Ver en el mapa</span>
                    </span>
                </a>
            @elseif ($message->type === WhatsappMessageType::Document && $mediaUrl)
                <a href="{{ $mediaUrl }}" target="_blank" rel="noopener"
                   class="-mx-1 mb-1.5 flex min-w-[220px] items-center gap-2.5 rounded-xl bg-gray-50 px-2.5 py-2 ring-1 ring-gray-950/5 hover:bg-gray-100 dark:bg-white/5 dark:ring-white/10 dark:hover:bg-white/10">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300">
                        <x-filament::icon icon="heroicon-m-document-text" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="block truncate text-[13.5px] font-semibold">{{ $message->meta['filename'] ?? $message->meta['file_name'] ?? ($isCustomer && filled($message->body) ? $message->body : 'Documento') }}</span>
                        <span class="block text-[11px] text-gray-600 uppercase dark:text-gray-400">{{ pathinfo((string) $message->media_path, PATHINFO_EXTENSION) }}</span>
                    </span>
                </a>
            @elseif ($message->type === WhatsappMessageType::Other && blank($message->body))
                <div class="text-[13px] text-gray-600 italic dark:text-gray-400">Sticker o mensaje no compatible</div>
            @endif

            @if ($isCustomer && $mediaUrl && in_array($message->type, [WhatsappMessageType::Image, WhatsappMessageType::Document], true) && $this->canUseCustomerRecord())
                @php $filedAs = $this->filedMessages[$message->id] ?? null; @endphp
                <div class="-mx-0.5 mb-1 flex items-center">
                    @if ($filedAs)
                        <span class="inline-flex items-center gap-1 rounded-full bg-teal-50 px-2 py-0.5 text-[11px] font-semibold text-teal-800 ring-1 ring-teal-600/20 dark:bg-teal-500/15 dark:text-teal-200 dark:ring-teal-400/20">
                            <x-filament::icon icon="heroicon-m-folder" class="h-3 w-3" />
                            En expediente · {{ $filedAs }}
                        </span>
                    @else
                        {{ ($this->fileToRecordAction)(['message' => $message->id]) }}
                    @endif
                </div>
            @endif

            @if (filled($message->body) && ! ($message->type === WhatsappMessageType::Document && $isCustomer && $mediaUrl))
                <span class="break-words whitespace-pre-line">{{ $message->body }}</span>
            @endif

            <span class="float-right mt-1.5 ml-2 flex translate-y-0.5 items-center gap-0.5 text-[11px] leading-none text-gray-600 dark:text-gray-400">
                {{ $time?->format('h:i a') }}
                @unless ($isCustomer)
                    @include('filament.whatsapp-conversations.partials.receipt', ['message' => $message, 'size' => 'h-4 w-4'])
                @endunless
            </span>

            @if ($status === WhatsappMessage::STATUS_FAILED)
                <div class="clear-both mt-1.5 flex items-center justify-end gap-2 border-t border-red-200 pt-1 text-xs text-red-700 dark:border-red-500/30 dark:text-red-300">
                    No se envió
                    @if ($isAnalyst)
                        <button type="button" wire:click="retryMessage({{ $message->id }})" class="font-semibold underline">Reintentar</button>
                    @endif
                </div>
            @endif
        </div>
    </div>
@endif
