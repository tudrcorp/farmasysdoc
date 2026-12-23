<div
    wire:poll.{{ $pollSeconds }}s="refresh"
    x-data="{
        closing: false,
        ringTimer: null,
        clock: Math.floor(Date.now() / 1000),
        clockTimer: null,
        ring() {
            const sound = window.farmadocNotificationSound;
            if (! sound) return;
            sound.play();
            sound.vibrate();
        },
        startRinging() {
            this.ring();
            clearInterval(this.ringTimer);
            this.ringTimer = setInterval(() => {
                if (this.$root.querySelector('[data-wa-incoming-open]')) this.ring(); else clearInterval(this.ringTimer);
            }, 30000);
        },
        waited(ts) {
            const s = Math.max(0, this.clock - ts);
            if (s < 60) return 'hace instantes';
            const m = Math.floor(s / 60);
            if (m < 60) return 'hace ' + m + ' min';
            const h = Math.floor(m / 60);
            return 'hace ' + h + ' h ' + (m % 60) + ' min';
        },
        init() {
            this.clockTimer = setInterval(() => this.clock = Math.floor(Date.now() / 1000), 15000);
        },
        destroy() {
            clearInterval(this.ringTimer);
            clearInterval(this.clockTimer);
        },
    }"
    x-on:{{ $soundEvent }}.window="closing = false; $nextTick(() => startRinging())"
    x-on:farmadoc-whatsapp-incoming-closed.window="closing = true; clearInterval(ringTimer)"
    class="wa-incoming-root"
>
    <style>
        .wa-incoming-root { --wa-bg: #ffffff; --wa-fg: #0f172a; --wa-muted: #64748b; --wa-line: #e2e8f0; --wa-soft: #f1f5f9; --wa-accent: #0d9488; --wa-accent-fg: #ffffff; --wa-danger: #dc2626; --wa-warn: #b45309; --wa-warn-bg: #fef3c7; }
        .dark .wa-incoming-root { --wa-bg: #111827; --wa-fg: #f1f5f9; --wa-muted: #94a3b8; --wa-line: #1f2937; --wa-soft: #1f2937; --wa-accent: #14b8a6; --wa-accent-fg: #042f2e; --wa-danger: #f87171; --wa-warn: #fbbf24; --wa-warn-bg: rgba(251, 191, 36, .12); }
        .wa-incoming-backdrop { position: fixed; inset: 0; z-index: 60; display: flex; align-items: center; justify-content: center; padding: 16px; background: rgba(15, 23, 42, .62); backdrop-filter: blur(2px); }
        .wa-incoming-card { width: 100%; max-width: 560px; max-height: calc(100vh - 32px); overflow-y: auto; border-radius: 20px; background: var(--wa-bg); color: var(--wa-fg); box-shadow: 0 25px 60px -12px rgba(0, 0, 0, .45); border: 1px solid var(--wa-line); }
        .wa-incoming-head { display: flex; align-items: center; gap: 12px; padding: 18px 20px 14px; border-bottom: 1px solid var(--wa-line); }
        .wa-incoming-pulse { position: relative; width: 12px; height: 12px; flex: none; border-radius: 999px; background: var(--wa-accent); }
        .wa-incoming-pulse::after { content: ''; position: absolute; inset: -6px; border-radius: 999px; border: 2px solid var(--wa-accent); animation: wa-incoming-ping 1.6s ease-out infinite; }
        @keyframes wa-incoming-ping { from { transform: scale(.6); opacity: .9; } to { transform: scale(1.6); opacity: 0; } }
        @media (prefers-reduced-motion: reduce) { .wa-incoming-pulse::after { animation: none; } }
        .wa-incoming-title { font-size: 17px; font-weight: 700; line-height: 1.25; margin: 0; }
        .wa-incoming-sub { font-size: 13px; color: var(--wa-muted); margin: 2px 0 0; }
        .wa-incoming-x { margin-left: auto; display: inline-flex; width: 36px; height: 36px; align-items: center; justify-content: center; border-radius: 10px; color: var(--wa-muted); }
        .wa-incoming-x:hover { background: var(--wa-soft); color: var(--wa-fg); }
        .wa-incoming-body { padding: 16px 20px; display: grid; gap: 14px; }
        .wa-incoming-client { display: flex; gap: 12px; align-items: center; }
        .wa-incoming-avatar { width: 48px; height: 48px; flex: none; border-radius: 999px; display: grid; place-items: center; font-weight: 700; background: var(--wa-soft); color: var(--wa-accent); font-size: 16px; }
        .wa-incoming-name { font-size: 16px; font-weight: 700; margin: 0; overflow-wrap: anywhere; }
        .wa-incoming-meta { display: flex; flex-wrap: wrap; gap: 6px 12px; font-size: 13px; color: var(--wa-muted); margin-top: 2px; }
        .wa-incoming-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .wa-incoming-chip { display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: var(--wa-soft); color: var(--wa-fg); }
        .wa-incoming-chip--warn { background: var(--wa-warn-bg); color: var(--wa-warn); }
        .wa-incoming-box { border-radius: 12px; background: var(--wa-soft); padding: 10px 12px; font-size: 13px; line-height: 1.45; white-space: pre-line; overflow-wrap: anywhere; }
        .wa-incoming-box strong { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--wa-muted); margin-bottom: 2px; }
        .wa-incoming-actions { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; padding: 0 20px 18px; }
        .wa-incoming-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 44px; padding: 0 14px; border-radius: 12px; font-size: 14px; font-weight: 600; border: 1px solid var(--wa-line); background: var(--wa-bg); color: var(--wa-fg); cursor: pointer; }
        .wa-incoming-btn:hover { background: var(--wa-soft); }
        .wa-incoming-btn:disabled { opacity: .6; cursor: wait; }
        .wa-incoming-btn svg { width: 18px; height: 18px; }
        .wa-incoming-btn--primary { grid-column: 1 / -1; background: var(--wa-accent); border-color: var(--wa-accent); color: var(--wa-accent-fg); min-height: 48px; font-size: 15px; }
        .wa-incoming-btn--primary:hover { filter: brightness(1.05); background: var(--wa-accent); }
        .wa-incoming-btn--danger { color: var(--wa-danger); }
        .wa-incoming-btn--ghost { grid-column: 1 / -1; border-color: transparent; color: var(--wa-muted); min-height: 38px; font-weight: 500; }
        .wa-incoming-form { display: grid; gap: 8px; padding: 0 20px 18px; }
        .wa-incoming-label { font-size: 13px; font-weight: 600; }
        .wa-incoming-input { width: 100%; border-radius: 10px; border: 1px solid var(--wa-line); background: var(--wa-bg); color: var(--wa-fg); padding: 8px 10px; font-size: 14px; }
        .wa-incoming-input:focus { outline: 2px solid var(--wa-accent); outline-offset: 0; }
        .wa-incoming-error { font-size: 12px; color: var(--wa-danger); }
        .wa-incoming-form-actions { display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap; }
        .wa-incoming-queue { border-top: 1px solid var(--wa-line); padding: 12px 20px 16px; }
        .wa-incoming-queue h3 { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--wa-muted); margin: 0 0 6px; }
        .wa-incoming-queue button { display: flex; width: 100%; align-items: center; gap: 8px; padding: 8px; border-radius: 10px; text-align: left; font-size: 13px; color: var(--wa-fg); }
        .wa-incoming-queue button:hover { background: var(--wa-soft); }
        .wa-incoming-queue small { margin-left: auto; color: var(--wa-muted); white-space: nowrap; }
        @media (max-width: 480px) { .wa-incoming-actions { grid-template-columns: 1fr; } .wa-incoming-backdrop { align-items: flex-end; padding: 0; } .wa-incoming-card { border-radius: 20px 20px 0 0; max-height: 92vh; } }
    </style>

    @if ($current !== null)
        <div class="wa-incoming-backdrop" x-show="! closing" x-cloak data-wa-incoming-open wire:key="wa-incoming-{{ $current['id'] }}-{{ $current['kind'] }}">
            <div
                class="wa-incoming-card"
                role="alertdialog"
                aria-modal="true"
                aria-labelledby="wa-incoming-title"
                aria-describedby="wa-incoming-desc"
                x-trap.noscroll="! closing"
                x-on:keydown.escape.prevent.stop="$wire.dismiss()"
            >
                <div class="wa-incoming-head">
                    <span class="wa-incoming-pulse" aria-hidden="true"></span>
                    <div>
                        <p class="wa-incoming-title" id="wa-incoming-title">{{ $current['title'] }}</p>
                        <p class="wa-incoming-sub" id="wa-incoming-desc">
                            @if ($current['kind'] === 'derived')
                                {{ $current['by'] ? $current['by'].' le pasó este caso' : 'Un compañero le pasó este caso' }} · decida si lo atiende.
                            @else
                                {{ $current['origin'] }} · esperando
                                <span x-text="waited({{ (int) $current['since_ts'] }})">{{ $current['since'] }}</span>
                            @endif
                        </p>
                    </div>
                    <button type="button" class="wa-incoming-x" wire:click="dismiss" wire:loading.attr="disabled" title="Cerrar el aviso (vuelve en {{ $snoozeMinutes }} min si nadie lo toma)" aria-label="Cerrar el aviso">
                        <x-filament::icon icon="heroicon-m-x-mark" class="h-5 w-5" />
                    </button>
                </div>

                <div class="wa-incoming-body">
                    <div class="wa-incoming-client">
                        <div class="wa-incoming-avatar" aria-hidden="true">{{ $current['initials'] }}</div>
                        <div style="min-width: 0">
                            <p class="wa-incoming-name">{{ $current['name'] }}</p>
                            <div class="wa-incoming-meta">
                                @if ($current['phone'])<span>{{ $current['phone'] }}</span>@endif
                                @if ($current['document'])<span>C.I. {{ $current['document'] }}</span>@endif
                            </div>
                        </div>
                    </div>

                    <div class="wa-incoming-chips">
                        <span class="wa-incoming-chip">{{ $current['origin'] }}</span>
                        @if ($current['reference'])<span class="wa-incoming-chip">Ref. {{ $current['reference'] }}</span>@endif
                        @if ($current['off_hours'])<span class="wa-incoming-chip wa-incoming-chip--warn">Llegó fuera de horario</span>@endif
                        @if ($current['kind'] === 'derived')<span class="wa-incoming-chip wa-incoming-chip--warn">Derivado a usted</span>@endif
                    </div>

                    @if ($current['reason'])
                        <div class="wa-incoming-box"><strong>Motivo</strong>{{ $current['reason'] }}</div>
                    @endif

                    @if ($current['summary'])
                        <div class="wa-incoming-box"><strong>Resumen</strong>{{ $current['summary'] }}</div>
                    @endif
                </div>

                @if ($mode === 'decline')
                    <form class="wa-incoming-form" wire:submit="decline({{ $current['id'] }})">
                        <label class="wa-incoming-label" for="wa-incoming-decline">¿Por qué no puede atender este caso?</label>
                        <textarea id="wa-incoming-decline" class="wa-incoming-input" rows="3" maxlength="500" wire:model="declineReason" placeholder="Ej.: estoy atendiendo un pedido urgente en caja." x-init="$nextTick(() => $el.focus())"></textarea>
                        @error('declineReason')<p class="wa-incoming-error">{{ $message }}</p>@enderror
                        <p class="wa-incoming-sub">El caso sigue disponible para sus compañeros. El motivo queda en la bitácora.</p>
                        <div class="wa-incoming-form-actions">
                            <button type="button" class="wa-incoming-btn" wire:click="cancelForm">Volver</button>
                            <button type="submit" class="wa-incoming-btn wa-incoming-btn--danger" wire:loading.attr="disabled" wire:target="decline">
                                <span wire:loading.remove wire:target="decline">Rechazar caso</span>
                                <span wire:loading wire:target="decline">Guardando…</span>
                            </button>
                        </div>
                    </form>
                @elseif ($mode === 'derive')
                    <form class="wa-incoming-form" wire:submit="derive({{ $current['id'] }})">
                        <label class="wa-incoming-label" for="wa-incoming-derive">¿A qué compañero se lo pasa?</label>
                        @if ($colleagues === [])
                            <p class="wa-incoming-sub">No hay otros analistas de la bandeja conectados en este momento. Puede tomarlo usted o rechazarlo para que lo vea el resto cuando se conecte.</p>
                        @else
                            <select id="wa-incoming-derive" class="wa-incoming-input" wire:model="deriveTo" x-init="$nextTick(() => $el.focus())">
                                <option value="">Elija un analista…</option>
                                @foreach ($colleagues as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </select>
                            @error('deriveTo')<p class="wa-incoming-error">{{ $message }}</p>@enderror
                            <label class="wa-incoming-label" for="wa-incoming-derive-note">Nota para su compañero (opcional)</label>
                            <textarea id="wa-incoming-derive-note" class="wa-incoming-input" rows="2" maxlength="500" wire:model="deriveNote" placeholder="Ej.: es cliente frecuente, pide el mismo tratamiento del mes pasado."></textarea>
                            @error('deriveNote')<p class="wa-incoming-error">{{ $message }}</p>@enderror
                        @endif
                        <div class="wa-incoming-form-actions">
                            <button type="button" class="wa-incoming-btn" wire:click="cancelForm">Volver</button>
                            @if ($colleagues !== [])
                                <button type="submit" class="wa-incoming-btn" wire:loading.attr="disabled" wire:target="derive">
                                    <span wire:loading.remove wire:target="derive">Derivar caso</span>
                                    <span wire:loading wire:target="derive">Derivando…</span>
                                </button>
                            @endif
                        </div>
                    </form>
                @else
                    <div class="wa-incoming-actions">
                        <button type="button" class="wa-incoming-btn wa-incoming-btn--primary" wire:click="take({{ $current['id'] }})" wire:loading.attr="disabled" wire:target="take">
                            <x-filament::icon icon="heroicon-m-hand-raised" wire:loading.remove wire:target="take" />
                            <span wire:loading.remove wire:target="take">Tomar caso</span>
                            <span wire:loading wire:target="take">Tomando…</span>
                        </button>
                        <button type="button" class="wa-incoming-btn" wire:click="startDerive">
                            <x-filament::icon icon="heroicon-m-arrow-uturn-right" />
                            Derivar a un compañero
                        </button>
                        <button type="button" class="wa-incoming-btn wa-incoming-btn--danger" wire:click="startDecline">
                            <x-filament::icon icon="heroicon-m-no-symbol" />
                            Rechazar
                        </button>
                        <button type="button" class="wa-incoming-btn wa-incoming-btn--ghost" wire:click="dismiss" wire:loading.attr="disabled" wire:target="dismiss">
                            Cerrar aviso · vuelve en {{ $snoozeMinutes }} min si nadie lo toma
                        </button>
                    </div>
                @endif

                @if ($others !== [] || $more > 0)
                    <div class="wa-incoming-queue">
                        <h3>También esperan ({{ count($others) + $more }})</h3>
                        @foreach ($others as $item)
                            <button type="button" wire:click="focus({{ $item['id'] }})" wire:key="wa-incoming-other-{{ $item['id'] }}">
                                <span class="wa-incoming-avatar" style="width:28px;height:28px;font-size:11px">{{ $item['initials'] }}</span>
                                <span>{{ $item['name'] }}@if ($item['kind'] === 'derived') · derivado a usted @endif</span>
                                <small x-text="waited({{ (int) $item['since_ts'] }})">{{ $item['since'] }}</small>
                            </button>
                        @endforeach
                        @if ($more > 0)
                            <p class="wa-incoming-sub" style="padding: 4px 8px 0">y {{ $more }} más en la bandeja.</p>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    @endif
</div>
