@props([
    'model',                // propriété Livewire (tableau) qui reçoit les valeurs cochées
    'options',              // [valeur => libellé]
    'all',                  // texte quand rien n'est coché, ex. « Tous les types »
    'noun',                 // ex. « types sélectionnés »
    'live' => true,         // true : appel serveur à l'application ; false : envoyé avec la prochaine action
    'disabled' => false,
    'width' => '100%',
])
{{--
    Menu déroulant à cases à cocher avec recherche.
    Les choix restent dans le navigateur (draft) jusqu'à « Appliquer » ou la fermeture du menu.
    wire:ignore protège les lignes générées par Alpine ; la clé change avec les options,
    ce qui recrée le menu quand le serveur propose une autre liste.
--}}
@php
    $items = collect($options)->map(fn ($label, $value) => ['v' => (string) $value, 'l' => (string) $label])->values()->all();
    $key   = 'ms-' . $model . '-' . md5(json_encode([$items, $all, $disabled]));
    $link  = 'font-size:11px; background:none; border:none; cursor:pointer; padding:0;';
@endphp
<div wire:ignore wire:key="{{ $key }}"
     x-data="{
        model: {{ Js::from($model) }},
        items: {{ Js::from($items) }},
        open: false,
        q: '',
        draft: [],
        ordered: [],
        get applied() { return Array.from(this.$wire[this.model] || []).map(String) },
        norm(s) { return s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase() },
        get visible() {
            const words = this.norm(this.q).split(/\s+/).filter(Boolean);
            return this.ordered.filter(o => words.every(w => this.norm(o.l).includes(w)));
        },
        get label() {
            const sel = this.open ? this.draft : this.applied;
            if (!sel.length) return {{ Js::from($all) }};
            if (sel.length === 1) return this.items.find(o => o.v === sel[0])?.l ?? sel[0];
            return sel.length + ' ' + {{ Js::from($noun) }};
        },
        show() {
            this.draft = this.applied;
            this.ordered = [...this.items].sort((a, b) => this.draft.includes(b.v) - this.draft.includes(a.v));
            this.q = '';
            this.open = true;
            this.$nextTick(() => this.$refs.search.focus());
        },
        selectVisible() { this.draft = [...new Set([...this.draft, ...this.visible.map(o => o.v)])] },
        apply() {
            if (!this.open) return;
            this.open = false;
            const same = this.draft.length === this.applied.length && this.draft.every(v => this.applied.includes(v));
            if (!same) this.$wire.set(this.model, [...this.draft], {{ $live ? 'true' : 'false' }});
        },
     }"
     x-on:click.outside="apply()"
     x-on:keydown.escape="apply()"
     style="position:relative; width:{{ $width }};">

    <button type="button" x-on:click="open ? apply() : show()" x-bind:aria-expanded="open" @disabled($disabled)
            style="width:100%; border:1px solid #d1d5db; border-radius:7px; padding:8px 10px; font-size:13px; color:#111827; text-align:left; display:flex; align-items:center; justify-content:space-between; gap:8px; {{ $disabled ? 'background:#f9fafb; cursor:not-allowed; opacity:.6;' : 'background:#fff; cursor:pointer;' }}">
        <span x-text="label" x-bind:title="label" style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">{{ $all }}</span>
        <svg width="12" height="12" viewBox="0 0 12 12" fill="none" style="flex-shrink:0;">
            <path d="M2 4l4 4 4-4" stroke="#6b7280" stroke-width="1.5" stroke-linecap="round"/>
        </svg>
    </button>

    <div x-show="open"
         style="display:none; position:absolute; top:calc(100% + 4px); left:0; width:max(100%, 300px); max-width:90vw; box-sizing:border-box; background:#fff; border:1px solid #e5e7eb; border-radius:8px; box-shadow:0 8px 24px rgba(0,0,0,0.12); z-index:50;">

        <div style="padding:10px 12px; border-bottom:1px solid #f3f4f6;">
            <input type="text" x-ref="search" x-model="q" x-on:keydown.enter.prevent placeholder="Rechercher..." aria-label="Rechercher"
                   style="width:100%; box-sizing:border-box; border:1px solid #d1d5db; border-radius:6px; padding:7px 10px; font-size:12px; color:#111827; outline:none;">
            <div style="display:flex; justify-content:space-between; gap:10px; margin-top:8px;">
                <button type="button" x-on:click="selectVisible()" style="{{ $link }} color:#1B2F6E;">Tout sélectionner</button>
                <button type="button" x-on:click="draft = []" style="{{ $link }} color:#B91C1C;">Tout désélectionner</button>
            </div>
        </div>

        <div style="max-height:240px; overflow-y:auto; padding:4px 0;">
            <template x-for="o in visible" x-bind:key="o.v">
                <label style="display:flex; align-items:center; gap:8px; padding:7px 12px; cursor:pointer; font-size:12px; color:#111827;"
                       onmouseover="this.style.background='#F7F8FC'" onmouseout="this.style.background='transparent'">
                    <input type="checkbox" x-bind:value="o.v" x-model="draft" style="accent-color:#1B2F6E; width:14px; height:14px; flex-shrink:0;">
                    <span x-text="o.l"></span>
                </label>
            </template>
            <p x-show="!visible.length" style="padding:12px; margin:0; font-size:12px; color:#6b7280; text-align:center;">Aucun résultat.</p>
        </div>

        <div style="padding:8px 12px; border-top:1px solid #f3f4f6; display:flex; align-items:center; justify-content:space-between;">
            <span x-text="draft.length + ' / ' + items.length" style="font-size:11px; color:#6b7280;"></span>
            <button type="button" x-on:click="apply()"
                    style="background:#1B2F6E; color:#fff; font-size:12px; font-weight:600; padding:6px 14px; border-radius:6px; border:none; cursor:pointer;">{{ $live ? 'Appliquer' : 'OK' }}</button>
        </div>
    </div>
</div>
