<x-mary-card class="border border-base-300 mt-2">
    <div class="grid gap-3">
        <div class="flex justify-between items-start gap-2">
            <div class="font-bold text-lg min-w-0 flex-1 wrap-anywhere">
                {{ $lunch->name }}
                <div class="flex flex-row flex-wrap gap-1 mt-1">
                    @if($lunch->start_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.start_at')) }} {{ $lunch->start_at->format('h:i A') }} on {{ $lunch->start_at->toFormattedDateString() }}" class="badge-soft badge-sm h-auto min-h-(--size) py-px leading-tight" />
                    @endif
                    @if($lunch->finish_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.finish_at')) }} {{ $lunch->finish_at->format('h:i A') }} on {{ $lunch->finish_at->toFormattedDateString() }}" class="badge-soft badge-sm h-auto min-h-(--size) py-px leading-tight" />
                    @endif
                </div>
                @if($related)
                    <div class="flex flex-row flex-wrap items-center gap-2 mt-1 min-w-0">
                        @if(class_basename($lunch->lunchable->getMorphClass()) == 'Person')
                            <x-mary-icon name="fas.user-circle" class="text-sm" />
                            <span class="text-sm min-w-0 wrap-anywhere">
                                <a href="{{ route('laravel-crm.people.show', $lunch->lunchable) }}" class="link link-hover link-primary">{{ $lunch->lunchable->name }}</a>
                            </span>
                        @elseif(class_basename($lunch->lunchable->getMorphClass()) == 'Organization')
                            <x-mary-icon name="fas.building" class="text-sm" />
                            <span class="text-sm min-w-0 wrap-anywhere">
                                <a href="{{ route('laravel-crm.organizations.show', $lunch->lunchable) }}" class="link link-hover link-primary">{{ $lunch->lunchable->name }}</a>
                            </span>
                        @endif
                    </div>
                @endif
            </div>
            @canany(['edit crm lunches', 'delete crm lunches'])
                <x-mary-dropdown right top>
                    <x-slot:trigger>
                        <x-mary-icon name="o-ellipsis-horizontal" />
                    </x-slot:trigger>
                    @can('edit crm lunches')
                        <x-mary-menu-item wire:click="edit" title="{{ ucfirst(__('laravel-crm::lang.edit')) }}" />
                    @endcan
                    @can('delete crm lunches')
                        <x-mary-menu-item onclick="document.getElementById('modalDeleteLunchItem{{ $lunch->id }}-{{ $this->getId() }}').showModal()" title="{{ ucfirst(__('laravel-crm::lang.delete')) }}" />
                    @endcan
                </x-mary-dropdown>
            @endcanany
        </div>

        @if($editing)
            <x-mary-form wire:submit="update">
                <div class="grid gap-3">
                    <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.subject')) }}" />
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3" x-data="{
                        snap15(el) {
                            if (!el.value) return;
                            const d = new Date(el.value);
                            d.setMinutes(Math.round(d.getMinutes() / 15) * 15, 0, 0);
                            const p = n => String(n).padStart(2, '0');
                            el.value = `${d.getFullYear()}-${p(d.getMonth()+1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`;
                            el.dispatchEvent(new Event('input'));
                        }
                    }">
                        <x-mary-datetime wire:model="start_at" label="{{ ucfirst(__('laravel-crm::lang.start_at')) }}" type="datetime-local" x-on:change="snap15($event.target)" />
                        <x-mary-datetime wire:model="finish_at" label="{{ ucfirst(__('laravel-crm::lang.finish_at')) }}" type="datetime-local" x-on:change="snap15($event.target)" />
                    </div>
                    <x-mary-choices wire:model="guests" label="{{ ucfirst(__('laravel-crm::lang.guests')) }}" :options="$guestOptions" search-function="searchGuests" :min-chars="1" placeholder="Search ..." searchable />
                    <x-mary-input wire:model="location" label="{{ ucfirst(__('laravel-crm::lang.location')) }}" />
                    <x-mary-textarea wire:model="description" label="{{ ucfirst(__('laravel-crm::lang.description')) }}" rows="5" />
                </div>
                <x-slot:actions>
                    <x-mary-button wire:click="cancel" label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" type="button" />
                    @can('edit crm lunches')
                        <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.save_changes')) }}" class="btn-primary text-white" type="submit" spinner="update" />
                    @endcan
                </x-slot:actions>
            </x-mary-form>
        @else
            <hr />
            <h2 class="font-bold">{{ ucfirst(__('laravel-crm::lang.guests')) }}</h2>
            @if(count($lunch->contacts) > 0)
                <div class="flex flex-row gap-2 flex-wrap mb-1">
                    @foreach($lunch->contacts as $contact)
                        <x-mary-icon name="fas.user-circle" class="text-sm" />
                        <span class="text-sm">
                            <a href="{{ route('laravel-crm.people.show', $contact->entityable) }}" class="link link-hover link-primary">{{ $contact->entityable->name }}</a>
                        </span>
                    @endforeach
                </div>
            @endif
            <hr />
            <h2 class="font-bold">{{ ucfirst(__('laravel-crm::lang.location')) }}</h2>
            {{ $lunch->location }}
            <hr />
            <h2 class="font-bold">{{ ucfirst(__('laravel-crm::lang.description')) }}</h2>
            {{ $lunch->description }}

            @can('delete crm lunches')
                <dialog id="modalDeleteLunchItem{{ $lunch->id }}-{{ $this->getId() }}" class="modal">
                    <div class="modal-box text-left">
                        <h3 class="text-lg font-bold">Delete lunch?</h3>
                        <p class="py-4">You're about to delete this lunch. This action cannot be reversed.</p>
                        <div class="modal-action">
                            <form method="dialog">
                                <button class="btn">{{ ucfirst(__('laravel-crm::lang.cancel')) }}</button>
                                <button wire:click="delete" class="btn btn-error text-white">{{ ucfirst(__('laravel-crm::lang.delete')) }}</button>
                            </form>
                        </div>
                    </div>
                </dialog>
            @endcan
        @endif
    </div>
</x-mary-card>

