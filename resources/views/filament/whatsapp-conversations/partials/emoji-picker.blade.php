{{--
    Selector de emojis de las bandejas WhatsApp (mismo archivo en IntegraCorp y Farmadoc).
    Inserta el emoji donde está el cursor del cuadro de respuesta y avisa el cambio («input») para que la bandeja
    lo vea como si se hubiera escrito. El catálogo vive en public/js/tdg-emojis.js y se carga una vez por página.

    Parámetros:
      $scope         selector del contenedor que tiene el cuadro de texto
      $target        selector del cuadro de texto dentro de ese contenedor
      $triggerClass  clases del botón, para que se vea como los demás de la barra
      $toggleEvent   (opcional) evento de ventana que lo abre o cierra (atajo de teclado)
--}}
@php
    $toggleEvent = $toggleEvent ?? null;
    $emojiAsset = 'js/tdg-emojis.js';
    $emojiVersion = is_file(public_path($emojiAsset)) ? filemtime(public_path($emojiAsset)) : 1;
@endphp

@assets
    <script src="{{ asset($emojiAsset) }}?v={{ $emojiVersion }}" defer></script>
    <style>
        .tdg-emo { position: relative; display: inline-flex; }
        .tdg-emo-pop { position: absolute; left: 0; bottom: calc(100% + 8px); z-index: 40; width: min(20.5rem, calc(100vw - 2rem)); display: grid; gap: 6px; padding: 8px; border-radius: 14px; background: #fff; color: #111827; border: 1px solid rgba(17, 24, 39, .12); box-shadow: 0 18px 40px rgba(15, 23, 42, .18); }
        .tdg-emo-search { width: 100%; border: 1px solid rgba(17, 24, 39, .18); border-radius: 9px; padding: 6px 9px; font: inherit; font-size: 13px; background: #f9fafb; color: inherit; }
        .tdg-emo-search:focus { outline: 2px solid rgba(13, 148, 136, .45); outline-offset: 0; }
        .tdg-emo-tabs { display: flex; gap: 2px; overflow-x: auto; scrollbar-width: none; }
        .tdg-emo-tab { flex: none; border: 0; background: none; border-radius: 8px; padding: 4px 6px; font-size: 17px; line-height: 1; cursor: pointer; opacity: .6; }
        .tdg-emo-tab:hover, .tdg-emo-tab[aria-selected="true"] { opacity: 1; background: rgba(17, 24, 39, .07); }
        .tdg-emo-title { font-size: 11px; font-weight: 700; letter-spacing: .03em; text-transform: uppercase; color: #6b7280; }
        .tdg-emo-grid { display: grid; grid-template-columns: repeat(8, 1fr); gap: 2px; max-height: 13.5rem; overflow-y: auto; overscroll-behavior: contain; }
        .tdg-emo-btn { border: 0; background: none; border-radius: 8px; height: 34px; font-size: 21px; line-height: 1; cursor: pointer; font-family: "Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", sans-serif; }
        .tdg-emo-btn:hover, .tdg-emo-btn:focus-visible { background: rgba(13, 148, 136, .12); outline: none; transform: scale(1.12); }
        .tdg-emo-empty { grid-column: 1 / -1; padding: 14px 4px; text-align: center; font-size: 12.5px; color: #6b7280; }
        .tdg-emo-foot { font-size: 11px; color: #6b7280; }
        .dark .tdg-emo-pop { background: #1f2937; color: #f3f4f6; border-color: rgba(255, 255, 255, .12); }
        .dark .tdg-emo-search { background: #111827; border-color: rgba(255, 255, 255, .15); }
        .dark .tdg-emo-tab:hover, .dark .tdg-emo-tab[aria-selected="true"] { background: rgba(255, 255, 255, .1); }
        .dark .tdg-emo-title, .dark .tdg-emo-empty, .dark .tdg-emo-foot { color: #9ca3af; }
        @media (prefers-reduced-motion: reduce) { .tdg-emo-btn:hover { transform: none; } }
    </style>
@endassets

<span
    class="tdg-emo"
    x-data="{
        open: false,
        q: '',
        tab: 'atencion',
        recent: [],
        words: null,
        storeKey: 'tdg-emojis-recientes',
        scope: @js($scope),
        target: @js($target),
        groups() { return Array.isArray(window.tdgEmojis) ? window.tdgEmojis : []; },
        norm(value) { return String(value || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim(); },
        load() {
            try {
                const saved = JSON.parse(localStorage.getItem(this.storeKey) || '[]');
                this.recent = Array.isArray(saved) ? saved.filter((item) => typeof item === 'string' && item.length <= 16).slice(0, 24) : [];
            } catch (error) { this.recent = []; }
            if (this.words === null) {
                this.words = {};
                for (const group of this.groups()) for (const [emoji, words] of group.items) this.words[emoji] = (this.words[emoji] ? this.words[emoji] + ' ' : '') + words;
            }
        },
        toggle() {
            this.open = ! this.open;
            if (! this.open) return;
            this.load();
            this.q = '';
            this.tab = this.recent.length > 0 ? 'recientes' : 'atencion';
            this.$nextTick(() => this.$refs.emojiSearch && this.$refs.emojiSearch.focus());
        },
        title() {
            if (this.norm(this.q) !== '') return 'Resultados';
            if (this.tab === 'recientes') return 'Usados hace poco';
            const group = this.groups().find((item) => item.key === this.tab);
            return group ? group.label : '';
        },
        list() {
            const needle = this.norm(this.q);
            if (needle !== '') {
                const seen = new Set();
                const found = [];
                for (const group of this.groups()) for (const [emoji, words] of group.items) {
                    if (! seen.has(emoji) && this.norm(words).includes(needle)) { seen.add(emoji); found.push(emoji); }
                }
                return found.slice(0, 96);
            }
            if (this.tab === 'recientes') return this.recent;
            const group = this.groups().find((item) => item.key === this.tab);
            return group ? group.items.map((item) => item[0]) : [];
        },
        label(emoji) { return (this.words && this.words[emoji] ? this.words[emoji].split(' ')[0] : 'emoji'); },
        field() {
            const box = this.$root.closest(this.scope);
            return box ? box.querySelector(this.target) : null;
        },
        pick(emoji) {
            const field = this.field();
            if (! field || field.disabled || field.readOnly) return;
            const start = Number.isInteger(field.selectionStart) ? field.selectionStart : field.value.length;
            const end = Number.isInteger(field.selectionEnd) ? field.selectionEnd : start;
            const limit = field.maxLength > 0 ? field.maxLength : Infinity;
            if (field.value.length - (end - start) + emoji.length > limit) return;
            field.focus();
            field.setRangeText(emoji, start, end, 'end');
            field.dispatchEvent(new Event('input', { bubbles: true }));
            this.recent = [emoji, ...this.recent.filter((item) => item !== emoji)].slice(0, 24);
            try { localStorage.setItem(this.storeKey, JSON.stringify(this.recent)); } catch (error) {}
        },
        searchKey(event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                const first = this.list()[0];
                if (first) this.pick(first);
            }
        },
    }"
    x-on:keydown.escape.stop="if (open) { open = false; field() && field().focus() }"
    x-on:click.outside="open = false"
    @if ($toggleEvent) x-on:{{ $toggleEvent }}.window="toggle()" @endif
>
    <button
        type="button"
        class="{{ $triggerClass }}"
        x-on:click="toggle()"
        x-bind:aria-expanded="open"
        aria-haspopup="dialog"
        title="Emojis{{ $toggleEvent ? ' (E)' : '' }}"
        aria-label="Insertar un emoji"
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="width: 18px; height: 18px"><circle cx="12" cy="12" r="9.5"/><path d="M8 14.5s1.5 2 4 2 4-2 4-2"/><path d="M9 9.5h.01M15 9.5h.01" stroke-width="2.6"/></svg>
    </button>

    <div class="tdg-emo-pop" x-cloak x-show="open" x-transition.origin.bottom.left role="dialog" aria-label="Emojis">
        <input type="search" x-ref="emojiSearch" class="tdg-emo-search" x-model="q" x-on:keydown="searchKey($event)" placeholder="Buscar: pago, moto, pastilla, gracias…" aria-label="Buscar emoji" autocomplete="off">
        <div class="tdg-emo-tabs" role="tablist" aria-label="Categorías de emojis" x-show="norm(q) === ''">
            <button type="button" class="tdg-emo-tab" role="tab" x-show="recent.length > 0" x-bind:aria-selected="tab === 'recientes'" x-on:click="tab = 'recientes'" title="Usados hace poco">🕘</button>
            <template x-for="group in groups()" x-bind:key="group.key">
                <button type="button" class="tdg-emo-tab" role="tab" x-bind:aria-selected="tab === group.key" x-on:click="tab = group.key" x-bind:title="group.label" x-text="group.icon"></button>
            </template>
        </div>
        <span class="tdg-emo-title" x-text="title()"></span>
        <div class="tdg-emo-grid" role="listbox" aria-label="Emojis">
            <template x-for="emoji in list()" x-bind:key="emoji">
                <button type="button" class="tdg-emo-btn" role="option" x-on:click="pick(emoji)" x-bind:title="label(emoji)" x-bind:aria-label="label(emoji)" x-text="emoji"></button>
            </template>
            <p class="tdg-emo-empty" x-show="list().length === 0" x-text="groups().length === 0 ? 'Cargando emojis…' : 'Ningún emoji coincide. Prueba con otra palabra.'"></p>
        </div>
        <span class="tdg-emo-foot">Se inserta donde está el cursor · Enter usa el primero · Esc cierra</span>
    </div>
</span>
