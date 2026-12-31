{{-- A combobox with its own list rather than Mary's `choices`, which renders
     every option on the server with ~1KB of markup each: 250 countries per
     address row, sent again on every Livewire update. Here they are sent as
     JSON, and the browser makes the elements.

     Keyed by model: @entangle binds once, so in repeated rows a morph after a
     delete would otherwise leave this select writing to the deleted row. The
     Livewire id is in there too because a page can hold two forms with the same
     property: the invoice form also has the "create product" dialog. --}}
@php
    $model = $attributes->whereStartsWith('wire:model')->first();
    $id ??= implode('-', array_filter(['crm-select', \Livewire\Livewire::current()?->getId(), str_replace('.', '-', $model)]));
    $hasError = $model && $errors->has($model);
@endphp
<div
    wire:key="{{ $id }}"
    x-data="{
        selection: @entangle($attributes->wire('model')),
        options: {{ json_encode($options) }},
        open: false,
        search: '',
        active: 0,
        moved: false,
        pointer: null,
        touched: false,
        get selectedName() {
            return this.options.find(option => option.id == this.selection)?.name ?? this.selection ?? ''
        },
        get matches() {
            return this.open ? this.options.filter(option => this.plain(option.name).includes(this.plain(this.search))) : []
        },
        get selectedIndex() {
            return this.options.findIndex(option => option.id == this.selection)
        },
        plain(text) {
            return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[\u2018\u2019]/g, '\u0027').toLowerCase().trim()
        },
        show() {
            if (this.open) return
            this.search = ''
            this.open = true
            this.moved = false
            this.highlight(this.selectedIndex)
        },
        close() {
            this.open = false
            this.search = ''
            this.pointer = null
        },
        find(text) {
            this.open = true
            this.search = text
            this.moved = false
            this.highlight(this.closest(this.plain(text)))
        },
        closest(text) {
            if (! text) return this.selectedIndex
            const names = this.matches.map(option => this.plain(option.name))
            const exact = this.matches.findIndex((option, index) => names[index] === text || this.plain(String(option.id)) === text)
            return Math.max(0, exact < 0 ? names.findIndex(name => name.startsWith(text)) : exact)
        },
        move(step) {
            if (! this.open) return this.show()
            this.moved = true
            this.highlight(Math.min(Math.max(this.active + step, 0), Math.max(this.matches.length - 1, 0)))
        },
        highlight(index) {
            this.active = index
            this.$nextTick(() => {
                const list = this.$refs.list
                const item = list.querySelectorAll('[role=option]')[index]
                if (! item) return
                if (item.offsetTop < list.scrollTop) list.scrollTop = item.offsetTop
                const overflow = item.offsetTop + item.offsetHeight - list.clientHeight
                if (overflow > list.scrollTop) list.scrollTop = overflow
            })
        },
        hover(event, index) {
            const place = event.screenX + ',' + event.screenY
            if (this.pointer && this.pointer !== place) this.active = index
            this.pointer = place
        },
        pick(option) {
            this.choose(option)
            this.touched ? this.$refs.input.blur() : this.reselect()
        },
        reselect() {
            this.$nextTick(() => this.open || this.selectText())
        },
        selectText() {
            const input = this.$refs.input
            if (document.activeElement === input) input.select()
        },
        choose(option) {
            if (! option) return
            this.selection = option.id
            this.close()
        },
        commit(text) {
            if (! this.open) return
            const typed = this.options.find(option => this.plain(option.name) === this.plain(text))
            if (! this.moved || typed === this.matches[this.active]) this.choose(typed)
            this.close()
        }
    }"
>
    <fieldset class="fieldset py-0">
        @if($label)
            <legend class="fieldset-legend mb-0.5">
                {{ $label }}
                @if($attributes->get('required'))
                    <span class="text-error">*</span>
                @endif
            </legend>
        @endif

        <div class="relative">
            {{-- For the browser's address autofill only. In a text field Chrome
                 types the country in its own language, such as Deutschland, but
                 it finds the right option in a select in any language.

                 It comes before the text field: with three or more addresses on
                 a form, Chrome takes only the first country field of a row that
                 is not the first or the last.

                 Not x-model: for a value that is not in the list it would show
                 the first option, and Chrome does not fill in what is there. --}}
            <select
                wire:ignore
                id="{{ $id }}-autofill"
                class="sr-only"
                tabindex="-1"
                aria-hidden="true"
                x-init="$el.replaceChildren(...options.map(option => new Option(option.name, option.id)))"
                x-effect="$el.value = selection"
                x-on:change="selection = $el.value"
            ></select>

            {{-- The arrow keys, Enter and Escape work the list; Tab leaves it.
                 Escape on an open list stops here, or it would also close the
                 drawer the select is in.

                 `change` takes a full name that was typed, or filled in by the
                 browser's address autofill. Only while the list is open: after
                 a pick it still reports the text that was searched for. Nor
                 when the arrow keys have moved on to another option. `blur`
                 does the same, as there is no `change` for text that the field
                 already held when it got the focus.

                 Autofill also sends `focus` to a field it only fills in, and
                 selecting the text there would move the focus to it.

                 Key code 229 is a key that an input method takes, such as the
                 Enter that confirms the letters typed so far. Not isComposing,
                 which is already false for that Enter in Safari.

                 No `required` on the input: a stored value that is missing
                 would then stop the whole form from saving, without a message
                 when the field is in a closed tab. --}}
            <input
                {{ $attributes->whereDoesntStartWith('wire:model')->except('required')->class(['select w-full', '!select-error' => $hasError]) }}
                id="{{ $id }}"
                type="text"
                role="combobox"
                autocomplete="off"
                aria-autocomplete="list"
                aria-controls="{{ $id }}-list"
                aria-label="{{ $label }}"
                @if($attributes->get('required')) aria-required="true" @endif
                x-ref="input"
                x-bind:value="open ? search : selectedName"
                x-bind:placeholder="selectedName"
                x-bind:aria-expanded="open"
                x-bind:aria-activedescendant="matches[active] ? '{{ $id }}-' + active : null"
                x-on:focus="selectText()"
                x-on:click="show()"
                x-on:input="find($event.target.value)"
                x-on:change="commit($event.target.value)"
                x-on:blur="commit($el.value)"
                x-on:keydown.capture="$event.keyCode === 229 && $event.stopImmediatePropagation()"
                x-on:keydown.down.prevent="move(1)"
                x-on:keydown.up.prevent="move(-1)"
                x-on:keydown.enter.prevent="open ? choose(matches[active]) : show(); reselect()"
                x-on:keydown.escape="open && $event.stopPropagation(); close(); reselect()"
            />

            {{-- wire:ignore: the server has no options to put in here, so a
                 morph must leave the list alone while it is open.

                 tabindex: browsers let Tab stop at an element that scrolls, and
                 the focus would be lost there as the list closes.

                 hover() ignores a pointer that has not moved: Safari sends a
                 `mousemove` after the arrow keys scroll the list under it.
                 pick() leaves the field after a tap, so that a phone closes its
                 keyboard, but not after a click, so that Tab goes on from it.
                 `pointerdown` tells them apart: Safari's `click` says `mouse`
                 for both.

                 `outline-hidden` marks the active option in a contrast theme,
                 which removes the background: it is an outline there, and
                 nothing otherwise. The offset keeps it inside the option, as
                 the list would cut it off. --}}
            <ul
                wire:ignore
                id="{{ $id }}-list"
                role="listbox"
                tabindex="-1"
                aria-label="{{ $label }}"
                x-ref="list"
                x-bind:class="{ hidden: ! open }"
                x-anchor.bottom-start="$refs.input"
                x-on:mousedown.prevent
                x-on:pointerdown="touched = $event.pointerType === 'touch'"
                class="hidden absolute z-50 w-full max-h-64 overflow-y-auto shadow-xl bg-base-100 border border-base-content/10 rounded-lg text-sm"
            >
                <template x-for="(option, index) in matches" x-bind:key="option.id">
                    <li
                        role="option"
                        class="px-3 py-2 cursor-pointer"
                        style="outline-offset: -2px"
                        x-bind:id="'{{ $id }}-' + index"
                        x-bind:aria-selected="option.id == selection"
                        x-bind:class="{ 'bg-primary/10 outline-hidden': index === active, 'font-semibold': option.id == selection }"
                        x-text="option.name"
                        x-on:mousemove="hover($event, index)"
                        x-on:click="pick(option)"
                    ></li>
                </template>
                <li x-show="open && ! matches.length" class="px-3 py-2">{{ ucfirst(__('laravel-crm::lang.no_results_found')) }}</li>
            </ul>
        </div>

        @if($hasError)
            <div class="text-error label-text-alt p-1">{{ $errors->first($model) }}</div>
        @endif
    </fieldset>
</div>
