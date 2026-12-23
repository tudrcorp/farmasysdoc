@php
    use App\Enums\WhatsappConversationHandler;
    use App\Enums\WhatsappConversationStatus;
    use App\Enums\WhatsappMessageAuthor;
    use App\Enums\WhatsappMessageType;
    use App\Filament\Resources\WhatsappConversations\Pages\WhatsappInbox;
    use App\Filament\Resources\WhatsappConversations\WhatsappConversationResource;
    use App\Models\WhatsappAgentSetting;
    use Carbon\CarbonInterface;
    use Illuminate\Support\Str;

    $conversation = $this->selectedConversation;
    $agentName = WhatsappAgentSetting::current()->agentDisplayName();
    $counts = $this->folderCounts;
    $awaitingStatuses = WhatsappConversationStatus::awaitingAnalyst();

    $initials = fn (string $name): string => mb_strtoupper(collect(preg_split('/\s+/u', trim($name)) ?: [])
        ->filter(fn ($part) => preg_match('/\p{L}/u', (string) $part) === 1)
        ->take(2)
        ->map(fn ($part) => mb_substr((string) $part, 0, 1))
        ->implode('')) ?: '#';

    $avatarPalette = [
        'bg-sky-100 text-sky-800 dark:bg-sky-500/20 dark:text-sky-200',
        'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-200',
        'bg-rose-100 text-rose-800 dark:bg-rose-500/20 dark:text-rose-200',
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/20 dark:text-emerald-200',
        'bg-violet-100 text-violet-800 dark:bg-violet-500/20 dark:text-violet-200',
        'bg-orange-100 text-orange-800 dark:bg-orange-500/20 dark:text-orange-200',
        'bg-blue-100 text-blue-800 dark:bg-blue-500/20 dark:text-blue-200',
        'bg-lime-100 text-lime-800 dark:bg-lime-500/20 dark:text-lime-200',
    ];
    $avatarColor = fn (?string $seed): string => $avatarPalette[crc32((string) $seed) % count($avatarPalette)];

    $statusDot = fn (?WhatsappConversationStatus $status): string => match ($status) {
        WhatsappConversationStatus::NeedsAnalyst => 'bg-red-500',
        WhatsappConversationStatus::PendingNextShift => 'bg-amber-500',
        WhatsappConversationStatus::InProgress => 'bg-teal-600',
        WhatsappConversationStatus::Bot => 'bg-indigo-500',
        default => 'bg-gray-400',
    };

    $waitingTone = fn (int $minutes): string => match (true) {
        $minutes >= 30 => 'bg-red-50 text-red-800 ring-red-600/15 dark:bg-red-500/15 dark:text-red-200 dark:ring-red-400/20',
        $minutes >= 10 => 'bg-amber-50 text-amber-800 ring-amber-600/15 dark:bg-amber-500/15 dark:text-amber-200 dark:ring-amber-400/20',
        default => 'bg-gray-100 text-gray-700 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10',
    };

    $waitingText = fn (int $minutes): string => $minutes < 60 ? 'Espera '.$minutes.' min' : 'Espera '.intdiv($minutes, 60).' h '.($minutes % 60).' min';

    $listTime = function (?CarbonInterface $at): string {
        if ($at === null) {
            return '';
        }
        $at = $at->timezone('America/Caracas');

        return match (true) {
            $at->isToday() => $at->format('h:i a'),
            $at->isYesterday() => 'Ayer',
            $at->greaterThan(now()->subDays(6)) => Str::ucfirst($at->locale('es')->isoFormat('dddd')),
            default => $at->format('d/m/y'),
        };
    };

    $dayLabel = function (CarbonInterface $at): string {
        $at = $at->timezone('America/Caracas');

        return match (true) {
            $at->isToday() => 'Hoy',
            $at->isYesterday() => 'Ayer',
            default => Str::ucfirst($at->locale('es')->isoFormat('dddd D [de] MMMM')),
        };
    };

    $previewIcon = fn (?WhatsappMessageType $type): ?string => match ($type) {
        WhatsappMessageType::Image => 'heroicon-m-camera',
        WhatsappMessageType::Audio => 'heroicon-m-microphone',
        WhatsappMessageType::Location => 'heroicon-m-map-pin',
        WhatsappMessageType::Document => 'heroicon-m-paper-clip',
        default => null,
    };

    $previewText = fn ($message): string => match (true) {
        $message === null => '',
        filled($message->body) => (string) $message->body,
        $message->type === WhatsappMessageType::Image => 'Foto',
        $message->type === WhatsappMessageType::Audio => 'Nota de voz',
        $message->type === WhatsappMessageType::Location => 'Ubicación',
        $message->type === WhatsappMessageType::Document => 'Documento',
        default => 'Mensaje',
    };

    $homeUrl = filament()->getUrl();
    $brandName = filament()->getBrandName() ?: 'Farmasys';

    $chip = 'inline-flex max-w-full items-center gap-1 truncate rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset';

    $listItems = $this->conversations;
    $hasBothGroups = $listItems->contains(fn ($item) => in_array($item->status, $awaitingStatuses, true))
        && $listItems->contains(fn ($item) => ! in_array($item->status, $awaitingStatuses, true));
@endphp

<x-filament-panels::page>
    <div
        wire:poll.{{ $this->pollInterval() }}.visible
        x-data="{
            details: false,
            listOpen: true,
            panelOpen: true,
            init() {
                try {
                    this.listOpen = localStorage.getItem('fd-wa-list-open') !== '0';
                    this.panelOpen = localStorage.getItem('fd-wa-panel-open') !== '0';
                } catch (error) {}
                this.$watch('listOpen', (value) => { try { localStorage.setItem('fd-wa-list-open', value ? '1' : '0') } catch (error) {} });
                this.$watch('panelOpen', (value) => { try { localStorage.setItem('fd-wa-panel-open', value ? '1' : '0') } catch (error) {} });
            },
            focusSearch(event) {
                const target = event.target;
                if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
                if (! this.$refs.search) return;
                event.preventDefault();
                this.listOpen = true;
                this.$nextTick(() => this.$refs.search.focus());
            },
            toggleDetails() {
                if (window.matchMedia('(min-width: 1280px)').matches) {
                    this.panelOpen = ! this.panelOpen;
                } else {
                    this.details = true;
                }
            },
            gridClasses() {
                const hasPanel = this.panelOpen && this.$wire.selectedId !== null;
                if (this.listOpen && hasPanel) return 'lg:grid-cols-[340px_minmax(0,1fr)] xl:grid-cols-[340px_minmax(0,1fr)_360px]';
                if (this.listOpen) return 'lg:grid-cols-[340px_minmax(0,1fr)]';
                if (hasPanel) return 'lg:grid-cols-[76px_minmax(0,1fr)] xl:grid-cols-[76px_minmax(0,1fr)_360px]';
                return 'lg:grid-cols-[76px_minmax(0,1fr)]';
            },
        }"
        x-on:keydown.slash.window="focusSearch($event)"
        x-bind:class="gridClasses()"
        class="fixed inset-0 grid h-dvh grid-cols-1 overflow-hidden bg-white text-gray-900 transition-[grid-template-columns] duration-200 dark:bg-gray-900 dark:text-white"
    >
        {{-- ═══════════ Lista de chats ═══════════ --}}
        <aside @class([
            'min-h-0 flex-col border-gray-200 bg-white lg:flex lg:border-r dark:border-white/10 dark:bg-gray-900',
            'hidden' => $conversation !== null,
            'flex' => $conversation === null,
        ]) aria-label="Lista de conversaciones">
            {{-- Lista colapsada: solo avatares --}}
            <div class="hidden min-h-0 flex-1 flex-col items-center gap-1 py-3" x-bind:class="! listOpen && 'lg:flex'">
                <a href="{{ $homeUrl }}" title="Volver a {{ $brandName }}" aria-label="Volver a {{ $brandName }}"
                    class="mb-1 flex h-10 w-10 items-center justify-center rounded-xl text-gray-600 ring-1 ring-gray-200 hover:bg-gray-50 hover:text-gray-900 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/5">
                    <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-5 w-5" />
                </a>
                <button type="button" x-on:click="listOpen = true" title="Mostrar la lista de chats" aria-label="Mostrar la lista de chats"
                    class="mb-2 flex h-10 w-10 items-center justify-center rounded-xl text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/10">
                    <x-filament::icon icon="heroicon-m-chevron-double-right" class="h-5 w-5" />
                </button>
                @if (($counts['por_atender'] ?? 0) > 0)
                    <button type="button" wire:click="selectFolder('por_atender')" x-on:click="listOpen = true" title="Por atender"
                        class="mb-2 flex h-6 min-w-6 items-center justify-center rounded-full bg-red-600 px-1.5 text-[11px] font-bold text-white">
                        {{ $counts['por_atender'] }}
                    </button>
                @endif
                <div class="flex min-h-0 w-full flex-1 flex-col items-center gap-2.5 overflow-y-auto px-2 pt-1.5 pb-3 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    @foreach ($listItems as $railItem)
                        @php
                            $railName = $railItem->contact?->displayName() ?? 'Cliente';
                            $railSelected = $conversation?->id === $railItem->id;
                            $railUnread = $railItem->unread_count > 0 && $railItem->status !== WhatsappConversationStatus::Bot && ! $railSelected;
                        @endphp
                        <button type="button" wire:key="rail-{{ $railItem->id }}" wire:click="selectConversation({{ $railItem->id }})" title="{{ $railName }}" aria-label="Abrir chat de {{ $railName }}"
                            @class([
                                'relative shrink-0 rounded-full transition',
                                'ring-2 ring-teal-600 ring-offset-2 ring-offset-white dark:ring-teal-400 dark:ring-offset-gray-900' => $railSelected,
                                'mt-0.5' => $loop->first,
                                'hover:opacity-80' => ! $railSelected,
                            ])>
                            <span class="flex h-11 w-11 items-center justify-center rounded-full text-[13px] font-bold {{ $avatarColor($railItem->contact?->phone) }}">{{ $initials($railName) }}</span>
                            <span class="absolute right-0 bottom-0 h-3 w-3 rounded-full ring-2 ring-white dark:ring-gray-900 {{ $statusDot($railItem->status) }}"></span>
                            @if ($railUnread)
                                <span class="absolute -top-1 -right-1 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-teal-700 px-1 text-[10px] font-bold text-white ring-2 ring-white dark:ring-gray-900">{{ $railItem->unread_count }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>

            <div class="flex min-h-0 flex-1 flex-col" x-bind:class="! listOpen && 'lg:hidden'">
                <div class="flex flex-col gap-3.5 px-4 pt-4 pb-3">
                    <a href="{{ $homeUrl }}"
                        class="inline-flex h-9 w-fit items-center gap-1.5 rounded-xl px-2.5 -ml-1 text-[13px] font-semibold text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 hover:text-gray-950 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/5 dark:hover:text-white">
                        <x-filament::icon icon="heroicon-m-arrow-uturn-left" class="h-4 w-4" />
                        Volver a {{ $brandName }}
                    </a>
                    <div class="flex items-center justify-between gap-3">
                        <div class="flex min-w-0 flex-col gap-0.5">
                            <h2 class="text-xl font-bold tracking-tight text-gray-950 dark:text-white">Chats</h2>
                            <span class="inline-flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-400">
                                <span class="h-2 w-2 rounded-full bg-green-600"></span>
                                {{ $agentName }} atendiendo · {{ $counts['asistente'] ?? 0 }} {{ ($counts['asistente'] ?? 0) === 1 ? 'chat' : 'chats' }}
                            </span>
                        </div>
                        <div class="flex items-center gap-1.5">
                            @if (filament()->hasDatabaseNotifications())
                                <div class="flex h-10 w-10 items-center justify-center">
                                    @livewire(filament()->getDatabaseNotificationsLivewireComponent(), [
                                        'lazy' => filament()->hasLazyLoadedDatabaseNotifications(),
                                        'position' => \Filament\Enums\DatabaseNotificationsPosition::Topbar,
                                    ], key('wa-inbox-database-notifications'))
                                </div>
                            @endif
                            <a href="{{ WhatsappConversationResource::getUrl('history') }}" title="Historial de conversaciones" aria-label="Historial de conversaciones"
                                class="flex h-10 w-10 items-center justify-center rounded-xl text-gray-600 ring-1 ring-gray-200 hover:bg-gray-50 hover:text-gray-900 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/5">
                                <x-filament::icon icon="heroicon-m-clock" class="h-5 w-5" />
                            </a>
                            <button type="button" x-on:click="listOpen = false" title="Ocultar la lista de chats" aria-label="Ocultar la lista de chats"
                                class="hidden h-10 w-10 items-center justify-center rounded-xl text-gray-500 hover:bg-gray-100 hover:text-gray-700 lg:flex dark:text-gray-400 dark:hover:bg-white/5">
                                <x-filament::icon icon="heroicon-m-chevron-double-left" class="h-5 w-5" />
                            </button>
                        </div>
                    </div>

                    <label class="flex h-11 items-center gap-2 rounded-xl bg-gray-100 px-3 ring-teal-600/40 focus-within:bg-white focus-within:ring-2 dark:bg-white/5 dark:focus-within:bg-white/10">
                        <x-filament::icon icon="heroicon-m-magnifying-glass" class="h-4 w-4 shrink-0 text-gray-500 dark:text-gray-400" />
                        <span class="sr-only">Buscar conversaciones</span>
                        <input type="search" x-ref="search" wire:model.live.debounce.350ms="search" placeholder="Nombre, teléfono o cédula"
                            class="w-full border-0 bg-transparent p-0 text-sm text-gray-900 placeholder:text-gray-500 focus:ring-0 dark:text-white dark:placeholder:text-gray-400">
                        <kbd class="hidden shrink-0 rounded-md bg-white px-1.5 text-[11px] font-semibold text-gray-600 ring-1 ring-gray-300 sm:inline dark:bg-white/10 dark:text-gray-300 dark:ring-white/10" title="Pulsa / para buscar">/</kbd>
                    </label>

                    <div role="tablist" aria-label="Carpetas" class="flex flex-wrap gap-1.5">
                        @foreach (WhatsappInbox::FOLDERS as $key => $folderItem)
                            @php
                                $active = $this->folder === $key;
                                $folderLabel = $key === 'asistente' ? $agentName : $folderItem['label'];
                                $folderCount = $counts[$key] ?? 0;
                            @endphp
                            <button type="button" role="tab" aria-selected="{{ $active ? 'true' : 'false' }}" wire:click="selectFolder('{{ $key }}')" @class([
                                'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full px-3 text-[13px] transition',
                                'bg-teal-700 font-semibold text-white shadow-sm dark:bg-teal-600' => $active,
                                'bg-white font-medium text-gray-700 ring-1 ring-gray-200 hover:bg-gray-50 dark:bg-transparent dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/5' => ! $active,
                            ])>
                                {{ $folderLabel }}
                                @if ($folderCount > 0)
                                    <span @class([
                                        'min-w-[20px] rounded-full px-1.5 text-center text-[11px] font-bold leading-5',
                                        'bg-white text-teal-800' => $active,
                                        'bg-red-600 text-white' => ! $active && $key === 'por_atender',
                                        'text-gray-600 dark:text-gray-400' => ! $active && $key !== 'por_atender',
                                    ])>{{ $folderCount }}</span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="flex min-h-0 flex-1 flex-col gap-0.5 overflow-y-auto px-2.5 pt-1 pb-3">
                    @forelse ($listItems as $item)
                        @php
                            $contactName = $item->contact?->displayName() ?? 'Cliente';
                            $last = $item->latestMessage;
                            $selected = $conversation?->id === $item->id;
                            $itemAwaiting = in_array($item->status, $awaitingStatuses, true);
                            $showUnread = $item->unread_count > 0 && $item->status !== WhatsappConversationStatus::Bot && ! $selected;
                            $waiting = $item->minutesWaitingForAnalyst();
                            $itemMine = $item->handled_by === WhatsappConversationHandler::Analyst && (int) $item->assigned_user_id === (int) auth()->id();
                            $prefix = match ($last?->author) {
                                WhatsappMessageAuthor::Agent => $agentName.': ',
                                WhatsappMessageAuthor::Analyst => $last->sent_by_user_id === auth()->id() ? 'Tú: ' : ($last->sentBy?->name ?? 'Analista').': ',
                                default => '',
                            };
                            $icon = $previewIcon($last?->type);
                            $previousItem = $loop->index > 0 ? $listItems[$loop->index - 1] : null;
                            $groupStarts = $hasBothGroups && ($previousItem === null || in_array($previousItem->status, $awaitingStatuses, true) !== $itemAwaiting);
                        @endphp

                        @if ($groupStarts)
                            <div class="px-2 pt-3 pb-1 text-[11px] font-semibold tracking-wider text-gray-600 uppercase first:pt-1 dark:text-gray-400">
                                {{ $itemAwaiting ? 'Esperando a una persona' : 'Otras conversaciones' }}
                            </div>
                        @endif

                        <button type="button" wire:key="conversation-{{ $item->id }}" wire:click="selectConversation({{ $item->id }})" @class([
                            'relative flex w-full gap-3 rounded-2xl p-3 text-left transition',
                            'bg-teal-50 shadow-[inset_3px_0_0_var(--color-teal-700)] dark:bg-teal-500/10 dark:shadow-[inset_3px_0_0_var(--color-teal-400)]' => $selected,
                            'hover:bg-gray-50 dark:hover:bg-white/5' => ! $selected,
                        ])>
                            <span class="relative shrink-0">
                                <span class="flex h-11 w-11 items-center justify-center rounded-full text-[15px] font-bold {{ $avatarColor($item->contact?->phone) }}">{{ $initials($contactName) }}</span>
                                <span class="absolute -right-px -bottom-px h-3 w-3 rounded-full ring-2 ring-white dark:ring-gray-900 {{ $statusDot($item->status) }}" title="{{ $item->status?->label() }}"></span>
                            </span>
                            <span class="flex min-w-0 flex-1 flex-col gap-1">
                                <span class="flex items-baseline justify-between gap-2">
                                    <span @class(['truncate text-[14px] text-gray-950 dark:text-white', 'font-bold' => $showUnread, 'font-semibold' => ! $showUnread])>{{ $contactName }}</span>
                                    <span @class(['shrink-0 text-xs', 'font-semibold text-teal-800 dark:text-teal-300' => $showUnread || $selected, 'text-gray-600 dark:text-gray-400' => ! $showUnread && ! $selected])>{{ $listTime($last?->created_at) }}</span>
                                </span>
                                <span class="flex items-center justify-between gap-2">
                                    <span @class(['flex min-w-0 items-center gap-1 text-[13px]', 'text-gray-900 dark:text-gray-100' => $showUnread, 'text-gray-600 dark:text-gray-400' => ! $showUnread])>
                                        @if ($last?->author && $last->author->isOutbound())
                                            @include('filament.whatsapp-conversations.partials.receipt', ['message' => $last, 'size' => 'h-4 w-4'])
                                        @endif
                                        @if ($icon)
                                            <x-filament::icon :icon="$icon" class="h-3.5 w-3.5 shrink-0 text-gray-500" />
                                        @endif
                                        <span class="truncate">{{ $prefix }}{{ Str::limit(str_replace("\n", ' ', $previewText($last)), 70) }}</span>
                                    </span>
                                    @if ($showUnread)
                                        <span class="flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-teal-700 px-1.5 text-[11px] font-bold text-white">{{ $item->unread_count }}</span>
                                    @endif
                                </span>
                                @php
                                    $hasChips = $itemMine || $waiting !== null || ($itemAwaiting && filled($item->escalation_reason))
                                        || ($item->handled_by === WhatsappConversationHandler::Analyst && $item->assignedUser)
                                        || $item->status === WhatsappConversationStatus::Bot
                                        || $item->status === WhatsappConversationStatus::Converted;
                                @endphp
                                @if ($hasChips)
                                    <span class="flex min-w-0 flex-wrap gap-1">
                                        @if ($itemMine && $item->isOpen())
                                            <span class="{{ $chip }} bg-teal-700 text-white ring-teal-700 dark:bg-teal-600 dark:ring-teal-600">Atiendes tú</span>
                                        @elseif ($item->handled_by === WhatsappConversationHandler::Analyst && $item->assignedUser && $item->isOpen())
                                            <span class="{{ $chip }} bg-gray-100 text-gray-700 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10">
                                                <x-filament::icon icon="heroicon-m-user" class="h-3 w-3 shrink-0" /> {{ $item->assignedUser->name }}
                                            </span>
                                        @endif
                                        @if ($waiting !== null)
                                            <span class="{{ $chip }} {{ $waitingTone($waiting) }}">
                                                <x-filament::icon icon="heroicon-m-clock" class="h-3 w-3 shrink-0" /> {{ $waitingText($waiting) }}
                                            </span>
                                        @endif
                                        @if ($itemAwaiting && filled($item->escalation_reason))
                                            <span class="{{ $chip }} bg-gray-100 text-gray-700 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10" title="{{ $item->escalation_reason }}">{{ Str::limit($item->escalation_reason, 34) }}</span>
                                        @endif
                                        @if ($item->status === WhatsappConversationStatus::Bot)
                                            <span class="{{ $chip }} bg-indigo-50 text-indigo-800 ring-indigo-600/15 dark:bg-indigo-500/15 dark:text-indigo-200 dark:ring-indigo-400/20">
                                                <x-filament::icon icon="heroicon-m-sparkles" class="h-3 w-3 shrink-0" /> {{ $item->stageLabel() !== '—' ? $item->stageLabel() : $agentName }}
                                            </span>
                                        @elseif ($item->status === WhatsappConversationStatus::Converted)
                                            <span class="{{ $chip }} bg-teal-50 text-teal-800 ring-teal-600/15 dark:bg-teal-500/15 dark:text-teal-200 dark:ring-teal-400/20">
                                                <x-filament::icon icon="heroicon-m-check" class="h-3 w-3 shrink-0" /> Pedido creado
                                            </span>
                                        @endif
                                    </span>
                                @endif
                            </span>
                        </button>
                    @empty
                        <div class="flex flex-col items-center gap-3 px-8 py-16 text-center">
                            <span class="flex h-14 w-14 items-center justify-center rounded-2xl bg-teal-50 dark:bg-teal-500/10">
                                <x-filament::icon icon="heroicon-o-inbox" class="h-7 w-7 text-teal-700 dark:text-teal-300" />
                            </span>
                            <span class="text-sm font-semibold text-gray-900 dark:text-white">Todo al día</span>
                            <span class="text-[13px] text-gray-600 dark:text-gray-400">{{ filled($this->search) ? 'No hay chats que coincidan con la búsqueda.' : 'No hay conversaciones en esta carpeta.' }}</span>
                        </div>
                    @endforelse
                </div>
            </div>
        </aside>

        {{-- ═══════════ Conversación ═══════════ --}}
        <section @class([
            'min-h-0 min-w-0 flex-col bg-gray-100 lg:flex dark:bg-gray-950',
            'flex' => $conversation !== null,
            'hidden' => $conversation === null,
        ])>
            @if ($conversation)
                @php
                    $contact = $conversation->contact;
                    $isOpen = $conversation->isOpen();
                    $isMine = $this->isMine($conversation);
                    $awaiting = in_array($conversation->status, $awaitingStatuses, true);
                    $waitingNow = $conversation->minutesWaitingForAnalyst();
                    [$statusText, $statusTone] = match (true) {
                        ! $isOpen => [$conversation->status?->label() ?? 'Finalizada', 'bg-gray-100 text-gray-700 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10'],
                        $isMine => ['Atiendes tú', 'bg-teal-50 text-teal-800 ring-teal-600/15 dark:bg-teal-500/15 dark:text-teal-200 dark:ring-teal-400/20'],
                        $awaiting => [$waitingNow !== null ? $waitingText($waitingNow) : 'Esperando a una persona', $waitingTone($waitingNow ?? 0)],
                        $conversation->isHandledByAgent() => ['Con '.$agentName, 'bg-indigo-50 text-indigo-800 ring-indigo-600/15 dark:bg-indigo-500/15 dark:text-indigo-200 dark:ring-indigo-400/20'],
                        default => ['Atiende '.($conversation->assignedUser?->name ?? 'un analista'), 'bg-gray-100 text-gray-700 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10'],
                    };
                    $document = $contact?->formattedDocument();
                    $escalatedAt = $conversation->escalated_at?->timezone('America/Caracas');
                @endphp

                <header class="flex min-h-[72px] shrink-0 flex-wrap items-center gap-3 border-b border-gray-200 bg-white px-3 py-3 sm:px-5 dark:border-white/10 dark:bg-gray-900">
                    <button type="button" wire:click="closeConversationPanel" class="-ml-1 flex h-10 w-10 items-center justify-center rounded-xl text-gray-600 hover:bg-gray-100 lg:hidden dark:text-gray-300 dark:hover:bg-white/10" aria-label="Volver a la lista">
                        <x-filament::icon icon="heroicon-m-arrow-left" class="h-5 w-5" />
                    </button>
                    <button type="button" x-on:click="toggleDetails()" title="Pedido y ficha del cliente" class="flex min-w-0 flex-1 basis-56 items-center gap-3 text-left">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full text-[15px] font-bold {{ $avatarColor($contact?->phone) }}">{{ $initials($contact?->displayName() ?? 'Cliente') }}</span>
                        <span class="flex min-w-0 flex-col gap-0.5">
                            <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="truncate text-base font-bold text-gray-950 dark:text-white">{{ $contact?->displayName() }}</span>
                                <span class="{{ $chip }} {{ $statusTone }} text-xs">{{ $statusText }}</span>
                            </span>
                            <span class="truncate text-[13px] text-gray-600 dark:text-gray-400">{{ $contact?->localPhone() }}{{ $document ? ' · '.$document : '' }}{{ $contact?->client_id ? ' · Registrado en caja' : '' }}</span>
                        </span>
                    </button>
                    <div class="flex shrink-0 flex-wrap items-center gap-2">
                        @php $callPhone = WhatsappInbox::callablePhone($conversation); @endphp
                        @if ($callPhone !== null)
                            <a href="whatsapp://send?phone={{ $callPhone }}"
                                x-on:click="$wire.logWhatsappCall()"
                                title="Abre este chat en WhatsApp Desktop (vinculado al número de Farmadoc). Allí pulsa el ícono del teléfono para llamar."
                                class="inline-flex h-10 items-center gap-1.5 rounded-xl px-3 text-sm font-semibold text-teal-800 ring-1 ring-teal-600/30 hover:bg-teal-50 dark:text-teal-200 dark:ring-teal-400/30 dark:hover:bg-teal-500/10">
                                <x-filament::icon icon="heroicon-m-phone" class="h-4 w-4" />
                                <span class="hidden sm:inline">Llamar</span>
                                <span class="sr-only sm:hidden">Llamar por WhatsApp</span>
                            </a>
                        @else
                            <span title="WhatsApp oculta el número de este cliente: no se le puede llamar desde aquí."
                                class="inline-flex h-10 cursor-not-allowed items-center gap-1.5 rounded-xl px-3 text-sm font-semibold text-gray-400 ring-1 ring-gray-200 dark:text-gray-500 dark:ring-white/10">
                                <x-filament::icon icon="heroicon-m-phone-x-mark" class="h-4 w-4" />
                                <span class="hidden sm:inline">Llamar</span>
                            </span>
                        @endif
                        {{ $this->takeAction }}
                        <div class="hidden items-center gap-2 2xl:flex">
                            {{ $this->returnToAgentAction }}
                            {{ $this->assignAction }}
                        </div>
                        <div class="2xl:hidden">
                            <x-filament-actions::group
                                :actions="[$this->returnToAgentAction, $this->assignAction, $this->historyAction, $this->closeAction]"
                                icon="heroicon-m-ellipsis-vertical"
                                color="gray"
                                tooltip="Más acciones"
                                dropdown-placement="bottom-end"
                            />
                        </div>
                        <div class="hidden 2xl:block">
                            <x-filament-actions::group
                                :actions="[$this->historyAction, $this->closeAction]"
                                icon="heroicon-m-ellipsis-vertical"
                                color="gray"
                                tooltip="Más acciones"
                                dropdown-placement="bottom-end"
                            />
                        </div>
                        <button type="button" x-on:click="toggleDetails()" aria-label="Mostrar u ocultar el pedido"
                            x-bind:title="panelOpen ? 'Ocultar el pedido' : 'Mostrar el pedido'"
                            class="flex h-10 w-10 items-center justify-center rounded-xl text-gray-600 ring-1 ring-gray-200 hover:bg-gray-50 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/5"
                            x-bind:class="panelOpen && 'xl:bg-teal-50 xl:text-teal-800 xl:ring-teal-600/20 xl:dark:bg-teal-500/10 xl:dark:text-teal-200'">
                            <x-filament::icon icon="heroicon-m-shopping-bag" class="h-5 w-5" />
                        </button>
                    </div>
                </header>

                @if ($isOpen && filled($conversation->escalation_reason) && ($awaiting || ! $conversation->isHandledByAgent()))
                    <div @class([
                        'mx-3 mt-3 flex shrink-0 items-start gap-3 rounded-2xl p-3 ring-1 sm:mx-5',
                        'bg-white ring-gray-200 dark:bg-gray-900 dark:ring-white/10' => ! ($awaiting && ! $isMine),
                        'bg-amber-50 ring-amber-300 dark:bg-amber-500/10 dark:ring-amber-400/30' => $awaiting && ! $isMine,
                    ])>
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300">
                            <x-filament::icon icon="heroicon-m-sparkles" class="h-4 w-4" />
                        </span>
                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="text-[13px] font-bold text-gray-950 dark:text-white">
                                {{ $awaiting && ! $isMine ? $agentName.' necesita a una persona' : 'Por qué '.$agentName.' pasó este chat' }}
                            </span>
                            <span class="text-[13px] text-gray-700 dark:text-gray-300">{{ $conversation->escalation_reason }}</span>
                        </div>
                        @if ($escalatedAt)
                            <span class="shrink-0 text-xs text-gray-600 dark:text-gray-400">{{ $escalatedAt->isToday() ? $escalatedAt->format('h:i a') : $escalatedAt->format('d/m h:i a') }}</span>
                        @endif
                    </div>
                @endif

                {{-- Mensajes --}}
                <div
                    wire:key="chat-{{ $conversation->id }}"
                    x-data="{
                        atBottom: true,
                        toBottom() { this.$el.scrollTop = this.$el.scrollHeight },
                    }"
                    x-init="$nextTick(() => toBottom()); new MutationObserver(() => { if (atBottom) $nextTick(() => toBottom()) }).observe($el, { childList: true, subtree: true })"
                    x-on:scroll.passive="atBottom = ($el.scrollHeight - $el.scrollTop - $el.clientHeight) < 140"
                    x-on:whatsapp-scroll-bottom.window="atBottom = true; $nextTick(() => toBottom())"
                    x-on:whatsapp-media-loaded="if (atBottom) toBottom()"
                    @if ($isOpen)
                        x-on:dragover.prevent="$el.classList.add('ring-4', 'ring-inset', 'ring-teal-500/50')"
                        x-on:dragleave.prevent="$el.classList.remove('ring-4', 'ring-inset', 'ring-teal-500/50')"
                        x-on:drop.prevent="$el.classList.remove('ring-4', 'ring-inset', 'ring-teal-500/50'); $dispatch('whatsapp-file-dropped', { file: $event.dataTransfer.files[0] })"
                    @endif
                    class="min-h-0 flex-1 overflow-y-auto px-3 py-4 sm:px-6"
                    aria-live="polite"
                >
                    <div class="mx-auto flex max-w-3xl flex-col">
                        @php $previous = null; @endphp
                        @forelse ($conversation->messages as $message)
                            @php
                                $at = $message->created_at;
                                $newDay = $previous === null || ! $previous->created_at->timezone('America/Caracas')->isSameDay($at->timezone('America/Caracas'));
                                $startsGroup = $newDay
                                    || $previous->author !== $message->author
                                    || $previous->author === WhatsappMessageAuthor::System
                                    || $previous->sent_by_user_id !== $message->sent_by_user_id
                                    || $previous->created_at->diffInMinutes($at) > 5;
                            @endphp
                            @if ($newDay)
                                <div class="sticky top-0 z-10 my-3 flex justify-center">
                                    <span class="rounded-full bg-white/95 px-3 py-1 text-xs font-semibold text-gray-700 shadow-sm ring-1 ring-gray-950/5 backdrop-blur dark:bg-gray-800/95 dark:text-gray-200 dark:ring-white/10">{{ $dayLabel($at) }}</span>
                                </div>
                            @endif
                            @include('filament.whatsapp-conversations.partials.message', ['message' => $message, 'startsGroup' => $startsGroup, 'agentName' => $agentName])
                            @php $previous = $message; @endphp
                        @empty
                            <div class="m-auto py-20 text-sm text-gray-600 dark:text-gray-400">Sin mensajes.</div>
                        @endforelse
                    </div>
                </div>

                {{-- Compositor --}}
                @if ($isOpen)
                    @if ($awaiting && ! $isMine)
                        <div class="mx-3 mb-2 flex shrink-0 flex-wrap items-center justify-between gap-3 rounded-2xl bg-white px-4 py-3 shadow-sm ring-1 ring-gray-200 sm:mx-5 dark:bg-gray-900 dark:ring-white/10">
                            <span class="min-w-0 flex-1 basis-64 text-[13px] text-gray-700 dark:text-gray-300">
                                <strong class="font-semibold text-gray-950 dark:text-white">{{ $agentName }} dejó de responder.</strong>
                                Toma el chat para atender al cliente, o escribe abajo y quedará a tu nombre.
                            </span>
                            {{ $this->takeAction }}
                        </div>
                    @endif

                    <footer
                        wire:key="composer-{{ $conversation->id }}"
                        wire:ignore
                        x-data="{
                            text: '',
                            replies: @js($this->quickReplies()),
                            file: null,
                            uploading: false,
                            progress: 0,
                            maxBytes: {{ WhatsappInbox::ATTACHMENT_MAX_KB * 1024 }},
                            get slashQuery() {
                                return this.text.startsWith('/') ? this.text.slice(1).trim().toLowerCase() : null;
                            },
                            get slashMatches() {
                                const query = this.slashQuery;
                                if (query === null) return [];
                                return this.replies.filter((reply) => query === '' || reply.label.toLowerCase().includes(query) || reply.text.toLowerCase().includes(query));
                            },
                            resize() {
                                const el = this.$refs.input;
                                el.style.height = 'auto';
                                el.style.height = Math.min(el.scrollHeight, 160) + 'px';
                            },
                            pick() { this.$refs.file.click() },
                            attach(selected) {
                                if (! selected) return;
                                if (selected.size > this.maxBytes) {
                                    alert('El archivo pesa más de 12 MB.');
                                    return;
                                }
                                this.clearFile(false);
                                const isImage = selected.type.startsWith('image/');
                                this.file = {
                                    name: selected.name || 'imagen.png',
                                    size: selected.size < 1048576 ? Math.max(1, Math.round(selected.size / 1024)) + ' KB' : (selected.size / 1048576).toFixed(1) + ' MB',
                                    isImage: isImage,
                                    preview: isImage ? URL.createObjectURL(selected) : null,
                                };
                                this.uploading = true;
                                this.progress = 0;
                                this.$wire.upload('attachment', selected,
                                    () => { this.uploading = false },
                                    () => { this.uploading = false; this.clearFile(false); alert('No se pudo subir el archivo. Intente de nuevo.') },
                                    (event) => { this.progress = event.detail.progress },
                                );
                                this.$nextTick(() => this.$refs.input.focus());
                            },
                            clearFile(notifyServer = true) {
                                if (this.file?.preview) URL.revokeObjectURL(this.file.preview);
                                this.file = null;
                                this.uploading = false;
                                if (this.$refs.file) this.$refs.file.value = '';
                                if (notifyServer) this.$wire.removeAttachment();
                            },
                            pasted(event) {
                                const item = Array.from(event.clipboardData?.items || []).find((entry) => entry.kind === 'file');
                                if (! item) return;
                                event.preventDefault();
                                this.attach(item.getAsFile());
                            },
                            enter(event) {
                                if (event.shiftKey) return;
                                event.preventDefault();
                                if (this.slashMatches.length > 0) {
                                    this.useReply(this.slashMatches[0].text, true);
                                    return;
                                }
                                this.send();
                            },
                            send() {
                                const body = this.text.trim();
                                if (this.file) {
                                    if (this.uploading) return;
                                    this.text = '';
                                    this.$nextTick(() => this.resize());
                                    this.$dispatch('whatsapp-scroll-bottom');
                                    this.$wire.sendAttachment(body);
                                    return;
                                }
                                if (body === '') return;
                                this.text = '';
                                this.$nextTick(() => this.resize());
                                this.$dispatch('whatsapp-scroll-bottom');
                                this.$wire.sendMessage(body);
                            },
                            useReply(reply, replaceSlash = false) {
                                if (replaceSlash || this.slashQuery !== null) {
                                    this.text = reply;
                                } else {
                                    this.text = this.text.trim() === '' ? reply : this.text.trimEnd() + ' ' + reply;
                                }
                                this.$nextTick(() => { this.resize(); this.$refs.input.focus(); });
                            },
                        }"
                        x-on:whatsapp-file-dropped.window="attach($event.detail.file)"
                        x-on:whatsapp-attachment-sent.window="clearFile(false)"
                        x-on:whatsapp-attachment-failed.window="clearFile(false)"
                        class="shrink-0 px-3 pt-1 pb-3 sm:px-5"
                    >
                        <div class="mx-auto flex max-w-3xl flex-col gap-2">
                            @if ($conversation->isHandledByAgent())
                                <div class="flex items-center gap-1.5 text-xs font-medium text-indigo-800 dark:text-indigo-300">
                                    <x-filament::icon icon="heroicon-m-sparkles" class="h-3.5 w-3.5 shrink-0" />
                                    {{ $agentName }} está atendiendo. Si escribes, tomas la conversación y {{ $agentName }} deja de responder.
                                </div>
                            @endif

                            <div class="-mx-1 flex gap-1.5 overflow-x-auto px-1 pb-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" aria-label="Respuestas rápidas">
                                <template x-for="reply in replies" :key="reply.label">
                                    <button type="button" x-on:click="useReply(reply.text)" x-bind:title="reply.text"
                                        class="h-8 shrink-0 rounded-full bg-white px-3 text-[13px] font-medium text-gray-700 ring-1 ring-gray-300 transition hover:bg-teal-50 hover:text-teal-900 hover:ring-teal-600/30 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-teal-500/10 dark:hover:text-teal-100"
                                        x-text="reply.label"></button>
                                </template>
                            </div>

                            {{-- Vista previa del adjunto --}}
                            <div x-show="file" x-cloak x-transition class="flex items-center gap-3 rounded-2xl bg-white p-2 pr-3 shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/10">
                                <template x-if="file && file.isImage">
                                    <img x-bind:src="file.preview" alt="Vista previa del adjunto" class="h-16 w-16 shrink-0 rounded-xl object-cover">
                                </template>
                                <template x-if="file && ! file.isImage">
                                    <span class="flex h-16 w-16 shrink-0 items-center justify-center rounded-xl bg-sky-50 text-sky-700 dark:bg-sky-500/10 dark:text-sky-300">
                                        <x-filament::icon icon="heroicon-o-document-text" class="h-8 w-8" />
                                    </span>
                                </template>
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-[13.5px] font-semibold text-gray-950 dark:text-white" x-text="file?.name"></div>
                                    <div class="text-xs text-gray-600 dark:text-gray-400" x-text="uploading ? 'Subiendo… ' + progress + '%' : file?.size + ' · listo para enviar'"></div>
                                    <div x-show="uploading" class="mt-1 h-1 w-full overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                                        <div class="h-full rounded-full bg-teal-600 transition-all" x-bind:style="'width: ' + progress + '%'"></div>
                                    </div>
                                </div>
                                <button type="button" x-on:click="clearFile()" class="flex h-9 w-9 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-white/10" aria-label="Quitar adjunto">
                                    <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                                </button>
                            </div>

                            <div class="relative" data-emoji-scope>
                                <div x-show="slashMatches.length > 0" x-cloak x-transition.origin.bottom.left
                                    class="absolute bottom-full left-0 z-20 mb-2 w-full max-w-md overflow-hidden rounded-2xl bg-white shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-800 dark:ring-white/10">
                                    <div class="border-b border-gray-100 px-3 py-2 text-xs font-semibold text-gray-600 dark:border-white/10 dark:text-gray-300">Respuestas rápidas · Enter usa la primera</div>
                                    <template x-for="(reply, index) in slashMatches" :key="reply.label">
                                        <button type="button" x-on:click="useReply(reply.text, true)" class="block w-full px-3 py-2 text-left hover:bg-gray-50 dark:hover:bg-white/5" x-bind:class="index === 0 && 'bg-teal-50/70 dark:bg-teal-500/10'">
                                            <span class="block text-[13px] font-semibold text-gray-950 dark:text-white" x-text="reply.label"></span>
                                            <span class="block truncate text-xs text-gray-600 dark:text-gray-400" x-text="reply.text"></span>
                                        </button>
                                    </template>
                                </div>

                                <div class="flex items-end gap-1.5 rounded-2xl bg-white p-1.5 shadow-sm ring-1 ring-gray-300 focus-within:ring-2 focus-within:ring-teal-600/50 dark:bg-gray-900 dark:ring-white/10">
                                    <button type="button" x-on:click="pick()" title="Adjuntar foto o archivo" aria-label="Adjuntar foto o archivo"
                                        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">
                                        <x-filament::icon icon="heroicon-m-paper-clip" class="h-5 w-5" />
                                    </button>
                                    @include('filament.whatsapp-conversations.partials.emoji-picker', [
                                        'scope' => '[data-emoji-scope]',
                                        'target' => 'textarea',
                                        'triggerClass' => 'flex h-10 w-10 shrink-0 items-center justify-center rounded-xl text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10',
                                    ])
                                    <input type="file" x-ref="file" class="hidden"
                                        accept="image/jpeg,image/png,image/webp,.pdf,.doc,.docx,.xls,.xlsx"
                                        x-on:change="attach($event.target.files[0])">
                                    <label class="flex min-w-0 flex-1">
                                        <span class="sr-only">Mensaje para el cliente</span>
                                        <textarea
                                            x-ref="input"
                                            x-model="text"
                                            x-on:input="resize()"
                                            x-on:paste="pasted($event)"
                                            x-on:keydown.enter="enter($event)"
                                            x-on:keydown.escape="if (slashQuery !== null) { text = ''; resize() }"
                                            x-bind:placeholder="file ? 'Agrega un comentario (opcional)' : 'Escribe una respuesta…  ( / respuestas rápidas )'"
                                            rows="1"
                                            maxlength="4000"
                                            class="block max-h-40 min-h-[40px] w-full flex-1 resize-none border-0 bg-transparent px-1 py-2.5 text-[14.5px] leading-5 text-gray-950 placeholder:text-gray-500 focus:ring-0 dark:text-white dark:placeholder:text-gray-400"
                                        ></textarea>
                                    </label>
                                    <button type="button" x-on:click="send()" x-bind:disabled="uploading || (! file && text.trim() === '')" title="Enviar (Enter)"
                                        class="flex h-10 shrink-0 items-center gap-1.5 rounded-xl bg-teal-700 px-4 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-800 disabled:cursor-not-allowed disabled:bg-gray-200 disabled:text-gray-500 dark:bg-teal-600 dark:hover:bg-teal-500 dark:disabled:bg-white/10 dark:disabled:text-gray-500">
                                        <span class="hidden sm:inline">Enviar</span>
                                        <x-filament::icon icon="heroicon-m-paper-airplane" class="h-4 w-4" />
                                    </button>
                                </div>
                            </div>
                            <div class="hidden text-[11px] text-gray-600 sm:block dark:text-gray-400">Enter envía · Shift + Enter salto de línea · 😊 emojis · arrastra o pega una foto para adjuntarla</div>
                        </div>
                    </footer>
                @else
                    <footer class="shrink-0 px-3 pb-3 sm:px-5">
                        <div class="mx-auto max-w-3xl rounded-2xl bg-white px-4 py-3 text-center text-[13px] text-gray-700 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-300 dark:ring-white/10">
                            Conversación finalizada. Si el cliente vuelve a escribir, se abre una nueva.
                        </div>
                    </footer>
                @endif
            @else
                <div class="flex flex-1 flex-col items-center justify-center gap-4 p-10 text-center">
                    <span class="flex h-20 w-20 items-center justify-center rounded-3xl bg-white shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-white/10">
                        <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="h-10 w-10 text-teal-700 dark:text-teal-300" />
                    </span>
                    <div class="text-lg font-bold text-gray-950 dark:text-white">Bandeja de pedidos por WhatsApp</div>
                    <p class="max-w-sm text-sm text-gray-700 dark:text-gray-300">
                        En <strong>Por atender</strong> están los clientes que {{ $agentName }} pasó al equipo. Elige un chat para responder; al escribir, la conversación queda a tu nombre.
                    </p>
                    <p class="text-xs text-gray-600 dark:text-gray-400">Pulsa <kbd class="rounded-md bg-white px-1.5 font-semibold ring-1 ring-gray-300 dark:bg-white/10 dark:ring-white/10">/</kbd> para buscar un chat.</p>
                </div>
            @endif
        </section>

        {{-- ═══════════ Pedido y ficha ═══════════ --}}
        @if ($conversation)
            <aside class="hidden min-h-0 flex-col border-l border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900" x-bind:class="panelOpen && 'xl:flex'" aria-label="Pedido y ficha del cliente">
                @include('filament.whatsapp-conversations.partials.details', ['conversation' => $conversation, 'agentName' => $agentName, 'closeAction' => "panelOpen = false"])
            </aside>

            <div x-show="details" x-cloak x-transition.opacity class="fixed inset-0 z-40 bg-gray-950/40 xl:hidden" x-on:click="details = false"></div>
            <aside x-show="details" x-cloak
                x-transition:enter="transition ease-out duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
                x-transition:leave="transition ease-in duration-150" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
                class="fixed inset-y-0 right-0 z-50 flex w-full max-w-sm flex-col bg-white shadow-2xl xl:hidden dark:bg-gray-900"
                aria-label="Pedido y ficha del cliente">
                @include('filament.whatsapp-conversations.partials.details', ['conversation' => $conversation, 'agentName' => $agentName, 'closeAction' => "details = false"])
            </aside>
        @endif
    </div>
</x-filament-panels::page>
