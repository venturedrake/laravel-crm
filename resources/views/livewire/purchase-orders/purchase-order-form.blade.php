<div>
    <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" class="mb-5" separator>
        <div class="grid gap-3" wire:key="details">
            <div
                class="autocomplete-input relative z-50"
                x-data="{ open: false }"
                @click.outside="open = false"
            >
                <x-mary-input
                    wire:model.live="person_name"
                    wire:keyup="searchPeople"
                    @focus="open = true"
                    @input="open = true"
                    @keydown.tab="open = false"
                    @keydown.escape="if (open) { open = false; $event.stopPropagation() }"
                    autocomplete="off"
                    label="{{ ucfirst(__('laravel-crm::lang.contact_person')) }}"
                    icon="fas.user"
                />
                @if($showPeople && !empty($people))
                    <div
                        x-show="open"
                        x-cloak
                        class="border border-solid border-primary absolute bg-base-100 dark:bg-base-200 z-40 w-96"
                    >
                        @foreach($people as $person)
                            <x-mary-list-item
                                wire:key="person-option-{{ $person->id }}"
                                wire:click="linkPerson({{ $person->id }})"
                                @click="open = false"
                                :item="$person"
                                class="cursor-pointer"
                            >
                                <x-slot:value>
                                    {{ $person->name }}
                                </x-slot:value>
                            </x-mary-list-item>
                        @endforeach
                    </div>
                @endif
                @if(! $person_id && $person_name)
                    <x-mary-badge value="New" class="badge-info badge-sm rounded-md autocomplete-new text-white" />
                @endif
            </div>
            <div
                class="autocomplete-input relative z-40"
                x-data="{ open: false }"
                @click.outside="open = false"
            >
                <x-mary-input
                    wire:model.live="organization_name"
                    wire:keyup="searchOrganizations"
                    @focus="open = true"
                    @input="open = true"
                    @keydown.tab="open = false"
                    @keydown.escape="if (open) { open = false; $event.stopPropagation() }"
                    autocomplete="off"
                    label="{{ ucfirst(__('laravel-crm::lang.organization')) }}"
                    icon="fas.building"
                />
                @if($showOrganizations && !empty($organizations))
                    <div
                        x-show="open"
                        x-cloak
                        class="border border-solid border-primary absolute bg-base-100 dark:bg-base-200 z-50 w-96"
                    >
                        @foreach($organizations as $organization)
                            <x-mary-list-item
                                wire:key="org-option-{{ $organization->id }}"
                                wire:click="linkOrganization({{ $organization->id }})"
                                @click="open = false"
                                :item="$organization"
                                class="cursor-pointer"
                            >
                                <x-slot:value>
                                    {{ $organization->name }}
                                </x-slot:value>
                            </x-mary-list-item>
                        @endforeach
                    </div>
                @endif
                @if(! $organization_id && $organization_name)
                    <x-mary-badge value="New" class="badge-info badge-sm rounded-md autocomplete-new text-white" />
                @endif
            </div>
            <div class="grid lg:grid-cols-2 gap-5 items-start">
                <x-mary-input wire:model="reference" label="{{ ucfirst(__('laravel-crm::lang.reference')) }}" />
                <x-crm-searchable-select label="{{ ucfirst(__('laravel-crm::lang.currency')) }}" wire:model.live="currency" :options="\VentureDrake\LaravelCrm\Http\Helpers\SelectOptions\currencyOptions()" />
            </div>
            <div class="grid lg:grid-cols-2 gap-5 items-start">
                <x-mary-datetime wire:model="issue_date" label="{{ ucfirst(__('laravel-crm::lang.issue_date')) }}" />
                <x-mary-datetime wire:model="delivery_date" label="{{ ucfirst(__('laravel-crm::lang.delivery_date')) }}" />
            </div>
            <x-mary-textarea wire:model="terms" label="{{ ucfirst(__('laravel-crm::lang.terms')) }}" rows="5" />
            <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.template')) }}" wire:model="pdf_template" :options="$this->pdfTemplateOptions()" :placeholder="$this->pdfTemplateDefaultLabel()" placeholder-value="" />
        </div>
    </x-mary-card>
    <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.delivery_details')) }}" separator>
        <div class="grid gap-3" wire:key="delivery">
            <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.type')) }}" wire:model.live="delivery_type" :options="$deliveryTypes" />
            @if(empty($deliveryAddresses))
                <p class="text-sm">
                    {{ ucfirst(__('laravel-crm::lang.no_delivery_addresses')) }}
                    @can('update', \VentureDrake\LaravelCrm\Models\Setting::class)
                        {{ ucfirst(__('laravel-crm::lang.delivery_address_add_in')) }}
                        <a class="link link-primary" href="{{ route('laravel-crm.settings.edit', ['tab' => 'general']).'#addresses' }}">{{ __('laravel-crm::lang.delivery_address_settings_link') }}</a>{{ __('laravel-crm::lang.delivery_address_or_pickup') }}
                    @else
                        {{ ucfirst(__('laravel-crm::lang.delivery_address_ask_administrator')) }}
                    @endcan
                </p>
                @error('delivery_address')
                    <p class="text-error text-sm" role="alert">{{ $message }}</p>
                @enderror
            @endif
            @if($delivery_type == 'deliver')
                @if(!empty($deliveryAddresses))
                    <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.delivery_address')) }}" wire:model="delivery_address" :options="$deliveryAddresses" placeholder="Select address" single />
                @endif
                <x-mary-textarea wire:model="delivery_instructions" label="{{ ucfirst(__('laravel-crm::lang.delivery_instructions')) }}" rows="5" />
            @endif
        </div>
    </x-mary-card>
</div>
<div>
    <livewire:crm-model-products :model="$fromModel ?? $purchaseOrder ?? null" :currency="$currency" creating="PurchaseOrder" :from="$fromModel ? class_basename($fromModel) : null" wire:key="model-products-{{ $purchaseOrder->id ?? 'new' }}" />
</div>
