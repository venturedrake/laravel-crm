<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header :title="$lead->title" class="mb-5 wrap-anywhere" progress-indicator >
        {{-- BADGES --}}
        <x-slot:badges>
            @if($lead->pipelineStage)
                <x-mary-badge :value="$lead->pipelineStage->name" class="badge badge-neutral text-white" />
            @endif
            @if($lead->isConverted())
                <x-mary-badge :value="ucfirst(__('laravel-crm::lang.converted')).' '.$lead->converted_at->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d'))" class="badge badge-success text-white" />
            @endif
        </x-slot:badges>
            
        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_leads')) }}" link="{{ url(route('laravel-crm.leads.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive />
            @hasdealsenabled
            @if($lead->isConverted())
                @if($lead->deal)
                    @can('view', $lead->deal)
                        | <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.deal')) }} {{ $lead->deal->deal_id }}" link="{{ route('laravel-crm.deals.show', $lead->deal) }}" class="btn-sm btn-outline" />
                    @endcan
                @endif
            @else
                @can('edit crm leads')
                    @can('create', \VentureDrake\LaravelCrm\Models\Deal::class)
                        | <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.convert')) }}" link="{{ route('laravel-crm.deals.create', ['model' => 'lead', 'id' => $lead->id]) }}" class="btn-sm btn-success text-white" responsive  />
                    @endcan
                @endcan
            @endif
            @endhasdealsenabled
            | <livewire:crm-activity-menu /> |
            @can('edit crm leads')
                <x-mary-button link="{{ url(route('laravel-crm.leads.edit', $lead)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @endcan
            @can('delete crm leads')
                <x-mary-button onclick="modalDeleteLead{{ $lead->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="lead" id="{{ $lead->id }}" />
            @endcan
        </x-slot:actions>
    </x-crm-header>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
        <div class="grid grid-cols-1 gap-y-5 min-w-0">
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" shadow separator>
                <div class="grid gap-y-3">
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.created')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $lead->created_at->diffForHumans() }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $lead->lead_id }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.value')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                       {{ crm_money($lead->amount, $lead->currency) }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.description')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $lead->description }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.lead_source')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $lead->leadSource->name ?? '-' }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.labels')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @foreach($lead->labels as $label)
                            <x-mary-badge :value="$label->name" class="badge-sm text-white" :style="'border-color: #'.$label->hex.'; background-color: #'.$label->hex" />
                        @endforeach
                    </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if( $lead->ownerUser)<a href="{{ route('laravel-crm.users.show', $lead->ownerUser) }}" class="link link-hover link-primary">{{ $lead->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                    <x-crm-custom-field-values :model="$lead"/>
                </div>
            </x-mary-card>
            <x-crm-custom-field-values :model="$lead" :group="true" />
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.contact')) }}" shadow separator>
                <div class="grid gap-y-5">
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.user-circle" />
                        <span class="min-w-0 wrap-anywhere">
                        <x-crm-record-link :record="$lead->personWithTrashed" route="laravel-crm.people.show" :label="$lead->personWithTrashed?->name" class="link link-hover link-primary" />
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.envelope" />
                        <span class="min-w-0 wrap-anywhere">
                        @if($email)
                        <a href="mailto:{{ $email->address }}">{{ $email->address }}</a> ({{ ucfirst((string) $email->type) }})
                        @endif
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.phone" />
                        <span class="min-w-0 wrap-anywhere">
                        @if($phone)
                        <a href="tel:{{ $phone->number }}">{{ $phone->number }}</a> ({{ ucfirst((string) $phone->type) }})
                        @endif
                        </span>
                    </div>
                </div>
            </x-mary-card>
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.organization')) }}" shadow separator>
                <div class="grid gap-y-5">
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.building" />
                        <span class="min-w-0 wrap-anywhere">
                        <x-crm-record-link :record="$lead->organizationWithTrashed" route="laravel-crm.organizations.show" :label="$lead->organizationWithTrashed?->name" />
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.map-marker" />
                        <span class="min-w-0 wrap-anywhere">
                        {{ ($address) ? \VentureDrake\LaravelCrm\Http\Helpers\AddressLine\addressSingleLine($address) : null }}
                        </span>
                    </div>
                </div>
            </x-mary-card>
        </div>
        <div class="grid grid-cols-1 min-w-0">
            <livewire:crm-activity-tabs :model="$lead" />
        </div>
    </div>
</div>
