<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header :title="$person->name" class="mb-5 wrap-anywhere" progress-indicator >
            
        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_people')) }}" link="{{ url(route('laravel-crm.people.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive />
            | <livewire:crm-activity-menu /> |
            @can('edit crm people')
                <x-mary-button link="{{ url(route('laravel-crm.people.edit', $person)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @endcan
            @can('delete crm people')
                <x-mary-button onclick="modalDeletePerson{{ $person->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="person" id="{{ $person->id }}" :warning="$person->deleteWarning()" />            @endcan
        </x-slot:actions>
    </x-crm-header>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
        <div class="grid grid-cols-1 gap-y-5 min-w-0">
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" shadow separator>
                <div class="grid gap-y-3">
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.first_name')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $person->first_name }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.middle_name')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $person->middle_name }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.last_name')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $person->last_name }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.gender')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ ucfirst((string) $person->gender) }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.birthday')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $person->birthday ? $person->birthday->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.description')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $person->description }}
                        </span>
                    </div>
                    @foreach($person->phones as $phone)
                        <div class="flex flex-row gap-5">
                            <strong>{{ ucfirst((string) $phone->type) }} {{ ucfirst(__('laravel-crm::lang.phone')) }}</strong>
                            <span class="min-w-0 wrap-anywhere">
                                <a href="tel:{{ $phone->number }}">{{ $phone->number }}</a> {{ ($phone->primary) ? '(Primary)' : null }}
                            </span>
                        </div>
                    @endforeach
                    @foreach($person->emails as $email)
                        <div class="flex flex-row gap-5">
                            <strong>{{ ucfirst((string) $email->type) }} {{ ucfirst(__('laravel-crm::lang.email')) }}</strong>
                            <span class="min-w-0 wrap-anywhere">
                                <a href="mailto:{{ $email->address }}">{{ $email->address }}</a> {{ ($email->primary) ? '(Primary)' : null }}
                            </span>
                        </div>
                    @endforeach
                    @foreach($person->addresses as $address)
                        <div class="flex flex-row gap-5">
                            <strong>{{ ($address->addressType) ? ucfirst($address->addressType->name).' ' : null }}{{ ucfirst(__('laravel-crm::lang.address')) }}</strong>
                            <span class="min-w-0 wrap-anywhere">
                                {{ \VentureDrake\LaravelCrm\Http\Helpers\AddressLine\addressSingleLine($address) }} {{ ($address->primary) ? '(Primary)' : null }}
                            </span>
                        </div>
                    @endforeach
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.labels')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @foreach($person->labels as $label)
                            <x-mary-badge :value="$label->name" class="badge-sm text-white" :style="'border-color: #'.$label->hex.'; background-color: #'.$label->hex" />
                        @endforeach
                    </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if( $person->ownerUser)<a href="{{ route('laravel-crm.users.show', $person->ownerUser) }}" class="link link-hover link-primary">{{ $person->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                    <x-crm-custom-field-values :model="$person" />
                </div>
            </x-mary-card>
            <x-crm-custom-field-values :model="$person" :group="true" />
            <livewire:crm-related-people :model="$person" />
            <livewire:crm-related-organizations :model="$person" />
           {{-- <livewire:crm-related-deals :model="$person" />--}}
        </div>
        <div class="grid grid-cols-1 min-w-0">
            <livewire:crm-activity-tabs :model="$person" />
        </div>
    </div>
</div>
