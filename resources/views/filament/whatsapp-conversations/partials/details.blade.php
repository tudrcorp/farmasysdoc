@php
    use App\Enums\PosHeldSaleStatus;
    use App\Enums\WhatsappFulfillmentType;
    use App\Enums\WhatsappImageKind;

    /**
     * @var \App\Models\WhatsappConversation $conversation
     * @var string $agentName
     * @var string $closeAction Expresión Alpine que cierra el panel.
     */
    $contact = $conversation->contact;
    $isOpen = $conversation->isOpen();
    $sectionTitle = 'text-xs font-bold tracking-wider text-gray-600 uppercase dark:text-gray-400';
    $label = 'text-xs text-gray-600 dark:text-gray-400';
    $value = 'text-[13.5px] text-gray-950 dark:text-gray-100';

    $recipes = $conversation->prescriptionReadings->filter(fn ($reading): bool => $reading->isRecipe());
    $pendingRecipes = $recipes->whereNull('validated_at');
    $hasControlled = $pendingRecipes->contains(fn ($reading): bool => (bool) $reading->has_controlled_substance);
    $missingProducts = $conversation->items->whereNull('product_id')->count();
    $hasAddress = filled($conversation->delivery_address) || $conversation->delivery_latitude !== null;

    $steps = [
        ['label' => 'Cliente', 'state' => $contact?->client_id !== null || (filled($contact?->full_name) && filled($contact?->document_number)) ? 'done' : 'todo'],
        ['label' => 'Productos', 'state' => $conversation->items->isEmpty() ? 'todo' : ($missingProducts > 0 ? 'warn' : 'done')],
        ['label' => 'Récipe', 'state' => $recipes->isEmpty() ? 'skip' : ($pendingRecipes->isNotEmpty() ? 'warn' : 'done')],
        ['label' => 'Entrega', 'state' => match (true) {
            $conversation->fulfillment_type === WhatsappFulfillmentType::Pickup => 'done',
            $conversation->fulfillment_type === WhatsappFulfillmentType::Delivery && $hasAddress => 'done',
            $conversation->fulfillment_type !== null => 'warn',
            default => 'todo',
        }],
    ];

    $stepBar = fn (string $state): string => match ($state) {
        'done' => 'bg-teal-700 dark:bg-teal-500',
        'warn' => 'bg-amber-500',
        'skip' => 'bg-gray-300 dark:bg-white/20',
        default => 'bg-gray-200 dark:bg-white/10',
    };
    $stepText = fn (string $state): string => match ($state) {
        'done' => 'text-teal-800 dark:text-teal-300',
        'warn' => 'text-amber-800 dark:text-amber-300',
        default => 'text-gray-600 dark:text-gray-400',
    };
    $stepHint = fn (string $state): string => match ($state) {
        'done' => 'listo',
        'warn' => 'por revisar',
        'skip' => 'no aplica',
        default => 'pendiente',
    };
@endphp

{{-- Encabezado --}}
<div class="flex shrink-0 flex-col gap-3 border-b border-gray-100 px-4 pt-4 pb-3.5 dark:border-white/5">
    <div class="flex items-center justify-between gap-2">
        <div class="flex min-w-0 items-center gap-2">
            <h2 class="text-base font-bold text-gray-950 dark:text-white">Pedido</h2>
            <span class="truncate rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-700 dark:bg-white/10 dark:text-gray-300" title="Etapa según {{ $agentName }}">{{ $conversation->stageLabel() }}</span>
        </div>
        <button type="button" x-on:click="{{ $closeAction }}" class="flex h-9 w-9 items-center justify-center rounded-xl text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-white/10" aria-label="Ocultar el pedido" title="Ocultar el pedido">
            <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
        </button>
    </div>
    <ol class="grid grid-cols-4 gap-1.5" aria-label="Pasos del pedido">
        @foreach ($steps as $step)
            <li class="flex flex-col gap-1.5" title="{{ $step['label'] }}: {{ $stepHint($step['state']) }}">
                <span class="h-1 rounded-full {{ $stepBar($step['state']) }}"></span>
                <span class="text-[11px] font-semibold {{ $stepText($step['state']) }}">{{ $step['label'] }}<span class="sr-only">: {{ $stepHint($step['state']) }}</span></span>
            </li>
        @endforeach
    </ol>
</div>

{{-- Cuerpo --}}
<div class="flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto px-4 py-4">
    @if ($conversation->order_id || $conversation->pos_held_sale_id)
        <div class="flex items-start gap-2.5 rounded-2xl bg-teal-50 p-3 text-[13px] text-teal-900 ring-1 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-100 dark:ring-teal-400/20">
            <x-filament::icon icon="heroicon-m-check-circle" class="mt-0.5 h-5 w-5 shrink-0" />
            <div>
                @if ($conversation->order)
                    Pedido con delivery <strong>{{ $conversation->order->order_number }}</strong> · {{ $conversation->branch?->name }}
                @elseif ($conversation->posHeldSale)
                    En «Ventas en pausa» de la caja de <strong>{{ $conversation->branch?->name }}</strong>
                    ({{ mb_strtolower((string) $conversation->fulfillment_type?->label()) }}) ·
                    {{ $conversation->posHeldSale->status === PosHeldSaleStatus::Completed ? 'Cobrada' : $conversation->posHeldSale->status?->label() }}
                @endif
            </div>
        </div>
    @endif

    @if ($isOpen && $pendingRecipes->isNotEmpty())
        <section class="flex flex-col gap-3 rounded-2xl bg-amber-50 p-3 ring-1 ring-amber-300 dark:bg-amber-500/10 dark:ring-amber-400/30">
            <div class="flex items-start gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-200">
                    <x-filament::icon icon="heroicon-m-shield-exclamation" class="h-4 w-4" />
                </span>
                <div class="flex min-w-0 flex-col gap-0.5">
                    <h3 class="text-sm font-bold text-amber-950 dark:text-amber-100">Valida {{ $pendingRecipes->count() === 1 ? 'el récipe' : 'los récipes' }} antes de crear el pedido</h3>
                    <p class="text-[13px] text-amber-900 dark:text-amber-200">
                        {{ $hasControlled ? 'Incluye un medicamento controlado: revisa firma, sello y fecha.' : 'Revisa que el récipe esté vigente y sea del paciente.' }}
                    </p>
                </div>
            </div>
            <div class="flex">{{ $this->validatePrescriptionsAction }}</div>
        </section>
    @endif

    {{-- Resumen del asistente --}}
    <section class="flex flex-col gap-2 rounded-2xl bg-indigo-50/60 p-3 ring-1 ring-indigo-600/10 dark:bg-indigo-500/10 dark:ring-indigo-400/20">
        <h3 class="flex items-center gap-1.5 text-[13px] font-bold text-indigo-900 dark:text-indigo-200">
            <x-filament::icon icon="heroicon-m-sparkles" class="h-4 w-4" /> Resumen de {{ $agentName }}
        </h3>
        <p class="text-[13px] leading-relaxed whitespace-pre-line text-gray-800 dark:text-gray-200">{{ $conversation->summary ?: 'Aún sin resumen.' }}</p>
        @if (filled($conversation->state['pending_question'] ?? null))
            <div class="rounded-xl bg-white/80 px-2.5 py-2 dark:bg-white/5">
                <div class="{{ $label }}">Última pregunta al cliente</div>
                <div class="{{ $value }}">{{ $conversation->state['pending_question'] }}</div>
            </div>
        @endif
        @if (filled($conversation->state['notes'] ?? null))
            <div><div class="{{ $label }}">Notas</div><div class="{{ $value }}">{{ $conversation->state['notes'] }}</div></div>
        @endif
    </section>

    {{-- Cliente --}}
    <section class="flex flex-col gap-2">
        <div class="flex min-h-8 items-center justify-between gap-2">
            <h3 class="{{ $sectionTitle }}">Cliente</h3>
            {{ $this->registerCustomerAction }}
        </div>
        <div class="flex items-start gap-3">
            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $contact?->full_name ?: 'Nombre sin confirmar' }}</span>
                <span class="text-[13px] text-gray-600 dark:text-gray-400">
                    {{ $contact?->formattedDocument() ?? 'Sin cédula' }}
                    @if (filled($contact?->profile_name))
                        · WhatsApp: {{ $contact->profile_name }}
                    @endif
                </span>
                <a href="https://wa.me/{{ $contact?->phone }}" target="_blank" rel="noopener" class="text-[13px] font-medium text-teal-800 hover:underline dark:text-teal-300">{{ $contact?->localPhone() }}</a>
            </div>
            <span @class([
                'inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset',
                'bg-teal-50 text-teal-800 ring-teal-600/20 dark:bg-teal-500/15 dark:text-teal-200 dark:ring-teal-400/20' => $contact?->client_id,
                'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-200 dark:ring-amber-400/20' => ! $contact?->client_id,
            ])>
                <x-filament::icon :icon="$contact?->client_id ? 'heroicon-m-check' : 'heroicon-m-exclamation-triangle'" class="h-3 w-3" />
                {{ $contact?->client_id ? 'En caja' : 'Sin registrar' }}
            </span>
        </div>
        @if ($contact?->client_data_mismatch)
            <div class="rounded-xl bg-amber-50 px-2.5 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">{{ $contact->client_data_mismatch_note }}</div>
        @endif
    </section>

    {{-- Expediente (solo casos derivados desde Sol2 / Sol3) --}}
    @php $record = $this->customerRecordSummary; @endphp
    @if ($record !== null)
        @php
            $hasAddress = $record['addresses'] !== [];
            $allergic = collect($record['patients'])->filter(fn ($patient) => filled($patient['allergies']));
            $chip = 'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset';
            $ok = 'bg-teal-50 text-teal-800 ring-teal-600/20 dark:bg-teal-500/15 dark:text-teal-200 dark:ring-teal-400/20';
            $missing = 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10';
            $bad = 'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/15 dark:text-red-300 dark:ring-red-400/20';
            $warn = 'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-500/15 dark:text-amber-200 dark:ring-amber-400/20';
        @endphp
        <section class="flex flex-col gap-2 rounded-2xl bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10" aria-label="Expediente del cliente">
            <div class="flex min-h-8 flex-wrap items-center justify-between gap-2">
                <h3 class="{{ $sectionTitle }} flex items-center gap-1.5">
                    <x-filament::icon icon="heroicon-m-folder-open" class="h-4 w-4" />
                    Expediente · {{ \App\Services\WhatsappAgent\WhatsappCustomerRecords::lineLabel($conversation) }}
                </h3>
                <div class="flex items-center gap-1">
                    {{ $this->recordPatientAction }}
                    {{ $this->uploadRecordDocumentAction }}
                </div>
            </div>

            <p class="text-xs text-gray-600 dark:text-gray-400">Lo que ya entregó el cliente. Pida solo lo que falta o lo vencido.</p>

            @if ($record['possible_match'] ?? null)
                <div class="flex flex-col gap-1.5 rounded-xl bg-amber-50 px-2.5 py-2 text-xs text-amber-900 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20">
                    <span>Hay un expediente con la misma cédula ({{ $record['possible_match']['document'] }}) a nombre de <b>{{ $record['possible_match']['name'] }}</b>{{ $record['possible_match']['phones'] ? ', números terminados en '.$record['possible_match']['phones'] : '' }}. Confirme con el cliente antes de unirlos.</span>
                    <div>{{ $this->linkRecordAction }}</div>
                </div>
            @endif

            <div class="flex flex-wrap gap-1.5">
                <span class="{{ $chip }} {{ $record['has_id_card'] ? $ok : $missing }}">
                    <x-filament::icon :icon="$record['has_id_card'] ? 'heroicon-m-check' : 'heroicon-m-minus'" class="h-3 w-3" /> Cédula
                </span>
                @if ($record['valid_recipe'])
                    <span class="{{ $chip }} {{ $ok }}"><x-filament::icon icon="heroicon-m-check" class="h-3 w-3" /> Récipe vigente{{ $record['valid_recipe']['until'] ? ' hasta '.$record['valid_recipe']['until'] : '' }}</span>
                @elseif ($record['expired_recipe'])
                    <span class="{{ $chip }} {{ $bad }}"><x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-3 w-3" /> Récipe vencido{{ $record['expired_recipe']['until'] ? ' el '.$record['expired_recipe']['until'] : '' }}</span>
                @else
                    <span class="{{ $chip }} {{ $missing }}"><x-filament::icon icon="heroicon-m-minus" class="h-3 w-3" /> Sin récipe</span>
                @endif
                <span class="{{ $chip }} {{ $hasAddress ? $ok : $missing }}">
                    <x-filament::icon :icon="$hasAddress ? 'heroicon-m-check' : 'heroicon-m-minus'" class="h-3 w-3" /> Dirección
                </span>
                @foreach ($allergic as $patient)
                    <span class="{{ $chip }} {{ $warn }}" title="Alergias de {{ $patient['name'] }}">
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-3 w-3" />
                        {{ $patient['is_holder'] ? 'Alergia' : \Illuminate\Support\Str::before($patient['name'], ' ') }}: {{ \Illuminate\Support\Str::limit($patient['allergies'], 40) }}
                    </span>
                @endforeach
            </div>

            @if ($record['patients'] !== [])
                <ul class="flex flex-col gap-1.5">
                    @foreach ($record['patients'] as $patient)
                        <li class="rounded-xl bg-white px-2.5 py-2 text-[13px] ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                            <span class="font-semibold text-gray-950 dark:text-white">{{ $patient['name'] }}</span>
                            <span class="text-xs text-gray-600 dark:text-gray-400">· {{ $patient['relationship'] }}{{ $patient['age'] !== null ? ' · '.$patient['age'].' años' : '' }}</span>
                            @if (filled($patient['conditions']))
                                <span class="block text-xs text-gray-700 dark:text-gray-300">Condiciones: {{ $patient['conditions'] }}</span>
                            @endif
                            @if (filled($patient['usual_treatment']))
                                <span class="block text-xs text-gray-700 dark:text-gray-300">Tratamiento: {{ $patient['usual_treatment'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($record['addresses'] !== [])
                <div class="flex flex-col gap-1">
                    <span class="{{ $label }}">Direcciones guardadas</span>
                    @foreach ($record['addresses'] as $address)
                        <span class="text-[13px] text-gray-800 dark:text-gray-200">
                            <x-filament::icon icon="heroicon-m-map-pin" class="inline h-3.5 w-3.5 text-gray-500" />
                            {{ $address['summary'] }}{{ $address['recipient'] ? ' · Recibe: '.$address['recipient'] : '' }}
                        </span>
                    @endforeach
                </div>
            @endif

            @if ($record['documents'] !== [])
                <div class="flex flex-col gap-1">
                    <span class="{{ $label }}">Documentos ({{ $record['documents_total'] }})</span>
                    @foreach ($record['documents'] as $document)
                        <a href="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('whatsapp-agent.record-document', now()->addMinutes(\App\Models\WhatsappRecordDocument::LINK_MINUTES), ['document' => $document['id']]) }}"
                           target="_blank" rel="noopener"
                           class="flex items-center gap-2 rounded-lg px-1.5 py-1 text-[13px] hover:bg-white dark:hover:bg-white/10">
                            <x-filament::icon :icon="$document['icon']" class="h-4 w-4 shrink-0 text-gray-500" />
                            <span class="min-w-0 flex-1 truncate text-gray-900 dark:text-gray-100">{{ $document['title'] }}{{ $document['patient'] ? ' · '.$document['patient'] : '' }}</span>
                            <span @class(['shrink-0 text-[11px]', 'font-semibold text-red-700 dark:text-red-300' => $document['expired'], 'text-gray-500' => ! $document['expired']])>
                                {{ $document['expired'] ? 'Vencido' : ($document['valid_until'] ? 'Hasta '.$document['valid_until'] : $document['date']) }}
                            </span>
                        </a>
                    @endforeach
                </div>
            @elseif (! $record['exists'])
                <p class="text-xs text-gray-600 dark:text-gray-400">Todavía no hay expediente. Se crea solo al guardar el primer documento, paciente o pedido con delivery.</p>
            @endif

            @if ($record['exists'] && \App\Filament\Resources\WhatsappCustomerRecords\WhatsappCustomerRecordResource::canViewAny())
                <a href="{{ \App\Filament\Resources\WhatsappCustomerRecords\WhatsappCustomerRecordResource::getUrl('view', ['record' => $record['record_id']]) }}" target="_blank" rel="noopener"
                   class="text-[13px] font-semibold text-teal-800 hover:underline dark:text-teal-300">Ver expediente completo →</a>
            @endif
        </section>
    @endif

    {{-- Productos --}}
    <section class="flex flex-col gap-2">
        <div class="flex min-h-8 items-center justify-between gap-2">
            <h3 class="{{ $sectionTitle }}">Productos{{ $conversation->items->isNotEmpty() ? ' · '.$conversation->items->count() : '' }}</h3>
            {{ $this->editItemsAction }}
        </div>
        @if ($conversation->items->isNotEmpty())
            <div class="flex flex-col divide-y divide-gray-100 rounded-2xl ring-1 ring-gray-200 dark:divide-white/5 dark:ring-white/10">
                @foreach ($conversation->items as $item)
                    <div class="flex items-start justify-between gap-3 px-3 py-2.5">
                        <div class="min-w-0">
                            <div @class(['text-[13.5px] font-semibold', 'text-gray-950 dark:text-gray-100' => $item->product_id !== null, 'text-amber-800 dark:text-amber-300' => $item->product_id === null])>
                                {{ $item->product?->name ?? $item->requested_name }}
                            </div>
                            @if ($item->product_id === null)
                                <div class="text-xs text-amber-800 dark:text-amber-300">No está en inventario: el equipo lo consigue (o elija el producto del catálogo)</div>
                            @elseif (filled($item->notes))
                                <div class="{{ $label }}">{{ $item->notes }}</div>
                            @endif
                        </div>
                        <span class="shrink-0 rounded-lg bg-gray-100 px-2 py-0.5 text-xs font-bold text-gray-800 dark:bg-white/10 dark:text-gray-200">
                            × {{ rtrim(rtrim(number_format((float) $item->quantity, 3, '.', ''), '0'), '.') }}
                        </span>
                    </div>
                @endforeach
            </div>
        @else
            <p class="rounded-2xl border border-dashed border-gray-300 px-3 py-3 text-[13px] text-gray-600 dark:border-white/15 dark:text-gray-400">Aún no hay productos. {{ $agentName }} los agrega mientras conversa, o usa «Editar».</p>
        @endif
    </section>

    {{-- Pago móvil gestionado por el asistente --}}
    @php
        $pm = is_array($conversation->pago_movil) ? $conversation->pago_movil : null;
        $pmStatus = $pm['status'] ?? null;
        [$pmLabel, $pmTone] = match ($pmStatus) {
            \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_CONCILIATED => ['Conciliado con el BDV', 'bg-teal-50 text-teal-900 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-100 dark:ring-teal-400/20'],
            \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_VERIFYING => ['Verificando con el BDV', 'bg-sky-50 text-sky-900 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/20'],
            \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_FAILED => ['No conciliado: revisar', 'bg-red-50 text-red-900 ring-red-600/20 dark:bg-red-500/10 dark:text-red-100 dark:ring-red-400/20'],
            default => ['Esperando el pago del cliente', 'bg-amber-50 text-amber-900 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-100 dark:ring-amber-400/20'],
        };
    @endphp
    @if ($pm !== null && $pmStatus !== null)
        <section class="flex flex-col gap-2">
            <h3 class="{{ $sectionTitle }}">Pago móvil</h3>
            <div class="flex flex-col gap-2 rounded-2xl p-3 ring-1 {{ $pmTone }}">
                <div class="flex items-center justify-between gap-2">
                    <span class="flex items-center gap-1.5 text-[13px] font-bold">
                        <x-filament::icon :icon="$pmStatus === \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_CONCILIATED ? 'heroicon-m-check-badge' : 'heroicon-m-device-phone-mobile'" class="h-4 w-4" />
                        {{ $pmLabel }}
                    </span>
                    @if (filled($pm['amount_ves'] ?? null))
                        <span class="text-sm font-bold">{{ \App\Support\WhatsappAgent\PagoMovilFormat::bolivares((float) $pm['amount_ves']) }}</span>
                    @endif
                </div>
                <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                    <div><dt class="opacity-75">Sucursal</dt><dd class="font-semibold">{{ $pm['branch'] ?? '—' }}</dd></div>
                    <div><dt class="opacity-75">Teléfono destino</dt><dd class="font-semibold">{{ $pm['destination_phone'] ?? '—' }}</dd></div>
                    @if (filled($pm['reference'] ?? null))
                        <div><dt class="opacity-75">Referencia</dt><dd class="font-semibold">{{ $pm['reference'] }}</dd></div>
                    @endif
                    @if (filled($pm['payer_phone'] ?? null))
                        <div><dt class="opacity-75">Pagó desde</dt><dd class="font-semibold">{{ $pm['payer_phone'] }}</dd></div>
                    @endif
                    @if (filled($pm['rate'] ?? null))
                        <div><dt class="opacity-75">Tasa usada</dt><dd class="font-semibold">{{ number_format((float) $pm['rate'], 2, ',', '.') }}</dd></div>
                    @endif
                    @if (filled($pm['attempts'] ?? null))
                        <div><dt class="opacity-75">Consultas al BDV</dt><dd class="font-semibold">{{ $pm['attempts'] }}</dd></div>
                    @endif
                </dl>
                @if ($pmStatus !== \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_CONCILIATED && filled($pm['last_bdv_message'] ?? null))
                    <p class="text-xs opacity-90">BDV: {{ $pm['last_bdv_message'] }}</p>
                @endif
                @if ($pmStatus === \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_CONCILIATED && filled($pm['checked_by'] ?? null))
                    <p class="text-xs opacity-90">Conciliado por {{ $pm['checked_by'] }}</p>
                @endif
                @if ($pmStatus !== \App\Services\WhatsappAgent\WhatsappPagoMovilService::STATUS_CONCILIATED && $conversation->isOpen())
                    <div class="flex items-center justify-between gap-2 border-t border-current/10 pt-2">
                        <span class="text-xs opacity-90">¿El cliente ya pagó? Verifícalo con el BDV.</span>
                        {{ $this->conciliatePagoMovilAction }}
                    </div>
                @endif
            </div>
        </section>
    @elseif ($conversation->isOpen())
        <section class="flex flex-col gap-2">
            <h3 class="{{ $sectionTitle }}">Pago móvil</h3>
            <div class="flex items-center justify-between gap-3 rounded-2xl bg-gray-50 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">
                <span class="text-xs text-gray-700 dark:text-gray-300">
                    {{ $agentName }} aún no envió datos de pago móvil. Si el cliente ya pagó, concílialo aquí.
                    @if (filled($pm['payer_phone'] ?? null))
                        <span class="mt-0.5 block font-semibold text-gray-950 dark:text-white">Pagó desde {{ \App\Support\WhatsappAgent\PagoMovilFormat::phoneForDisplay($pm['payer_phone']) }}</span>
                    @endif
                </span>
                {{ $this->conciliatePagoMovilAction }}
            </div>
        </section>
    @endif

    {{-- Entrega y pago --}}
    <section class="flex flex-col gap-2">
        <div class="flex min-h-8 items-center justify-between gap-2">
            <h3 class="{{ $sectionTitle }}">Entrega y pago</h3>
            {{ $this->editDeliveryAction }}
        </div>
        <div class="flex flex-col gap-3">
            <div class="flex items-start gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300">
                    <x-filament::icon :icon="$conversation->fulfillment_type === WhatsappFulfillmentType::Pickup ? 'heroicon-m-building-storefront' : 'heroicon-m-truck'" class="h-4 w-4" />
                </span>
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $conversation->fulfillment_type?->label() ?? 'Entrega sin definir' }}{{ filled($conversation->state['preferred_branch'] ?? null) ? ' · prefiere '.$conversation->state['preferred_branch'] : '' }}</span>
                    @if ($hasAddress)
                        <span class="text-[13px] text-gray-600 dark:text-gray-400">
                            {{ $conversation->delivery_address ?: 'Ubicación enviada por WhatsApp' }}
                            @if (filled($conversation->delivery_reference))
                                · {{ $conversation->delivery_reference }}
                            @endif
                            @if ($conversation->delivery_latitude !== null)
                                · <a href="https://www.google.com/maps?q={{ $conversation->delivery_latitude }},{{ $conversation->delivery_longitude }}" target="_blank" rel="noopener" class="font-medium text-teal-800 hover:underline dark:text-teal-300">Ver mapa</a>
                            @endif
                        </span>
                    @elseif ($conversation->fulfillment_type === WhatsappFulfillmentType::Delivery)
                        <span class="text-[13px] text-amber-800 dark:text-amber-300">Falta la dirección de entrega.</span>
                    @endif
                    @if (filled($conversation->delivery_recipient_name))
                        <span class="text-[13px] text-gray-600 dark:text-gray-400">Recibe: {{ $conversation->delivery_recipient_name }}{{ filled($conversation->delivery_recipient_phone) ? ' · '.$conversation->delivery_recipient_phone : '' }}</span>
                    @endif
                </div>
            </div>
            <div class="flex items-start gap-2.5">
                <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300">
                    <x-filament::icon icon="heroicon-m-credit-card" class="h-4 w-4" />
                </span>
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="text-sm font-semibold text-gray-950 dark:text-white">{{ $conversation->payment_method_note ?: 'Forma de pago sin definir' }}</span>
                    @if ($conversation->branch)
                        <span class="text-[13px] text-gray-600 dark:text-gray-400">Sucursal: {{ $conversation->branch->name }}</span>
                    @endif
                </div>
            </div>
        </div>
    </section>

    {{-- Fotos leídas --}}
    @if ($conversation->prescriptionReadings->isNotEmpty())
        <section class="flex flex-col gap-2">
            <div class="flex min-h-8 items-center justify-between gap-2">
                <h3 class="{{ $sectionTitle }}">Fotos leídas por {{ $agentName }}</h3>
            </div>
            <div class="flex flex-col divide-y divide-gray-100 rounded-2xl ring-1 ring-gray-200 dark:divide-white/5 dark:ring-white/10">
                @foreach ($conversation->prescriptionReadings as $reading)
                    <div class="flex flex-col gap-1.5 px-3 py-2.5">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <x-filament::badge color="gray" size="sm" :icon="$reading->image_kind?->icon()">{{ $reading->image_kind?->label() ?? 'Récipe médico' }}</x-filament::badge>
                            @if ($reading->isRecipe())
                                <x-filament::badge :color="$reading->legibility?->filamentColor() ?? 'gray'" size="sm">{{ $reading->legibility?->label() }}</x-filament::badge>
                            @endif
                            @if ($reading->has_controlled_substance)
                                <x-filament::badge color="danger" size="sm">Controlado</x-filament::badge>
                            @endif
                            <span @class(['text-xs', 'font-semibold text-teal-800 dark:text-teal-300' => $reading->validated_at, 'text-gray-600 dark:text-gray-400' => ! $reading->validated_at])>
                                {{ $reading->validated_at ? 'Validado por '.($reading->validatedBy?->name ?? 'analista') : 'Sin validar' }}
                            </span>
                        </div>
                        @if ($reading->image_kind === WhatsappImageKind::PaymentProof)
                            @php $payment = $reading->payment_data ?? []; @endphp
                            <dl class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-[13px]">
                                @foreach (['amount' => 'Monto', 'reference' => 'Referencia', 'bank' => 'Banco emisor', 'destination_bank' => 'Banco receptor', 'date' => 'Fecha', 'destination' => 'Destino'] as $paymentKey => $paymentLabel)
                                    @if (filled($payment[$paymentKey] ?? null))
                                        <div @class(['col-span-2' => in_array($paymentKey, ['bank', 'destination_bank', 'destination'], true)])>
                                            <dt class="{{ $label }}">{{ $paymentLabel }}</dt>
                                            <dd class="font-semibold text-gray-950 dark:text-gray-100">{{ $payment[$paymentKey] }}</dd>
                                        </div>
                                    @endif
                                @endforeach
                            </dl>
                        @elseif (! $reading->isRecipe())
                            <p class="text-[13px] text-gray-700 dark:text-gray-300">{{ $reading->description ?: '—' }}</p>
                        @endif
                        @forelse ($reading->items as $readingItem)
                            <div class="flex items-baseline justify-between gap-2 text-[13px] text-gray-800 dark:text-gray-200">
                                <span>{{ trim($readingItem->medication_name.' '.$readingItem->concentration) }}@if ($readingItem->quantity_text) <span class="text-gray-600 dark:text-gray-400">· {{ $readingItem->quantity_text }}</span>@endif</span>
                                @if ($readingItem->confidence !== null)
                                    <span @class(['shrink-0 text-[11px] font-semibold', 'text-red-700 dark:text-red-300' => (float) $readingItem->confidence < 0.7, 'text-gray-600 dark:text-gray-400' => (float) $readingItem->confidence >= 0.7])>{{ (int) round((float) $readingItem->confidence * 100) }}%</span>
                                @endif
                            </div>
                        @empty
                            @if ($reading->isRecipe())
                                <p class="text-[13px] text-gray-600 dark:text-gray-400">No se identificaron medicamentos.</p>
                            @endif
                        @endforelse
                        @if (filled($reading->doctor_name))
                            <div class="{{ $label }}">Médico: {{ $reading->doctor_name }}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</div>

{{-- Crear pedido --}}
@if ($isOpen)
    <div class="flex shrink-0 flex-col gap-2.5 border-t border-gray-200 bg-white px-4 pt-3 pb-4 dark:border-white/10 dark:bg-gray-900">
        <div class="flex items-center justify-between gap-2">
            <span class="text-[13px] font-semibold text-gray-950 dark:text-white">Crear el pedido</span>
            <span class="text-xs text-gray-600 dark:text-gray-400">en la sucursal que elijas</span>
        </div>
        <div class="grid grid-cols-2 gap-2">
            {{ $this->convertToPickupAction }}
            {{ $this->convertToDeliveryAction }}
        </div>
        @if ($pendingRecipes->isNotEmpty())
            <p class="text-center text-xs text-amber-800 dark:text-amber-300">Antes de crearlo, valida {{ $pendingRecipes->count() === 1 ? 'el récipe' : 'los récipes' }}.</p>
        @endif
    </div>
@endif
