<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header :title="$quote->title" class="mb-5 wrap-anywhere" progress-indicator >
        <x-slot:badges>
            @if($quote->pipelineStage)
                <x-mary-badge :value="$quote->pipelineStage->name" class="badge badge-neutral text-white" />
            @endif
            @if($quote->hasOrders())
                <span class="tooltip tooltip-bottom" data-tip="{{ $quote->lockReason() }}">
                    <x-mary-badge :value="ucfirst(__('laravel-crm::lang.ordered'))" icon="o-lock-closed" class="badge badge-warning" />
                </span>
            @endif
        </x-slot:badges>
        
        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_quotes')) }}" link="{{ url(route('laravel-crm.quotes.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive /> |
            @php
                    (!\VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal($quote) || ! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total($quote)) ? $quoteError = true : $quoteError = false;
            @endphp
                @if(! $quote->order && !$quoteError)
                    <livewire:crm-quote-send :key="'quote-send-'.$quote->id" :$quote />
                @endif
                @can('edit crm quotes')
                    @if($quoteError && ! $quote->isLocked())
                        <x-mary-button link="{{ url(route('laravel-crm.quotes.edit', $quote)) }}" class="btn-sm btn-warning" label="Error with quote, check amounts" />
                    @else
                        @if(!$quote->accepted_at && !$quote->rejected_at)
                            <x-mary-button wire:click="accept({{ $quote->id }})" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.accept')) }}" />
                            <x-mary-button wire:click="reject({{ $quote->id }})" class="btn-sm btn-error text-white" label="{{ ucfirst(__('laravel-crm::lang.reject')) }}" />
                        @elseif($quote->accepted_at && $quote->hasOrders() && ! $quote->orderComplete())
                            @hasordersenabled
                            <x-mary-button link="{{ route('laravel-crm.orders.create',['model' => 'quote', 'id' => $quote->id]) }}" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.create_order')) }}" />
                            @endhasordersenabled
                        @elseif($quote->accepted_at && ! $quote->hasOrders())
                            <x-mary-button wire:click="unaccept({{ $quote->id }})" class="btn-sm btn-outline"  label="{{ ucfirst(__('laravel-crm::lang.unaccept')) }}" />
                            @hasordersenabled
                            <x-mary-button link="{{ route('laravel-crm.orders.create',['model' => 'quote', 'id' => $quote->id]) }}" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.create_order')) }}" />
                            @endhasordersenabled
                        @elseif($quote->rejected_at)
                            <x-mary-button wire:click="unreject({{ $quote->id }})" class="btn-sm btn-outline"  label="{{ ucfirst(__('laravel-crm::lang.unreject')) }}" />
                        @endif
                    @endcan
                @endif
                @can('view crm quotes')
                    @if(! $quoteError)
                        <x-crm-pdf-preview-button :url="url(route('laravel-crm.quotes.preview', $quote))" :download-url="url(route('laravel-crm.quotes.download', $quote))" :title="$quote->title" />
                        <x-crm-get-link-button :model="$quote" />
                        <x-mary-button icon="o-arrow-down-tray" link="{{ url(route('laravel-crm.quotes.download', $quote)) }}" no-wire-navigate class="btn-sm btn-square btn-outline" />
                    @endif
                @endcan
            | <livewire:crm-activity-menu /> |
            @can('edit', $quote)
                <x-mary-button link="{{ url(route('laravel-crm.quotes.edit', $quote)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @elsecan('update', $quote)
                {{-- The tooltip sits on a wrapper: a disabled button takes no hover. --}}
                <span class="tooltip tooltip-left" data-tip="{{ $quote->lockReason() }}">
                    <x-mary-button icon="o-lock-closed" class="btn-sm btn-square btn-outline" disabled />
                </span>
            @endcan
            @can('delete', $quote)
                <x-mary-button onclick="modalDeleteQuote{{ $quote->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="quote" id="{{ $quote->id }}" />
            @elsecan('delete crm quotes')
                <span class="tooltip tooltip-left" data-tip="{{ $quote->deleteBlockedReason() }}">
                    <x-mary-button icon="o-trash" class="btn-sm btn-square btn-error text-white" disabled />
                </span>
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
                        {{ $quote->created_at->diffForHumans() }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $quote->quote_id }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.reference')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $quote->reference }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucwords(__('laravel-crm::lang.issue_date')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $quote->issue_at ? $quote->issue_at->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucwords(__('laravel-crm::lang.expiry_date')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $quote->expire_at ? $quote->expire_at->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.description')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $quote->description }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.labels')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @foreach($quote->labels as $label)
                                <x-mary-badge :value="$label->name" class="badge-sm text-white" :style="'border-color: #'.$label->hex.'; background-color: #'.$label->hex" />
                            @endforeach
                    </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if( $quote->ownerUser)<a href="{{ route('laravel-crm.users.show', $quote->ownerUser) }}" class="link link-hover link-primary">{{ $quote->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                    <x-crm-custom-field-values :model="$quote" />
                </div>
            </x-mary-card>
            <x-crm-custom-field-values :model="$quote" :group="true" />
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.contact')) }}" shadow separator>
                <div class="grid gap-y-5">
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.user-circle" />
                        <span class="min-w-0 wrap-anywhere">
                        <x-crm-record-link :record="$quote->personWithTrashed" route="laravel-crm.people.show" :label="$quote->personWithTrashed?->name" class="link link-hover link-primary" />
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
                        <x-crm-record-link :record="$quote->organizationWithTrashed" route="laravel-crm.organizations.show" :label="$quote->organizationWithTrashed?->name" />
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
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.quote_items')) }} ({{ $quote->quoteProducts->count() }})" shadow separator>
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead>
                        <tr>
                            <th scope="col" class="px-0">{{ ucfirst(__('laravel-crm::lang.item')) }}</th>
                            <th scope="col">{{ ucfirst(__('laravel-crm::lang.price')) }}</th>
                            <th scope="col">{{ ucfirst(__('laravel-crm::lang.quantity')) }}</th>
                            <th scope="col">{{ $taxName }}</th>
                            <th scope="col">{{ ucfirst(__('laravel-crm::lang.amount')) }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($quote->quoteProducts()->with(['product', 'productVariation'])->whereNotNull('product_id')->orderBy('order', 'asc')->orderBy('created_at', 'asc')->get() as $quoteProduct)
                            <tr class="align-baseline">
                                <td class="px-0">
                                    {{ $quoteProduct->displayName() }}
                                    @if($quoteProduct->displayCode())
                                        <br /><small>{{ $quoteProduct->displayCode() }}</small>
                                    @endif
                                    {{-- Inside the item cell, as on the PDF - in a row of its own it read as a separate line. --}}
                                    @if($quoteProduct->comments)
                                        <div class="mt-2 text-sm text-base-content/70">
                                            <span class="font-semibold">{{ ucfirst(__('laravel-crm::lang.comments')) }}:</span>
                                            {{ $quoteProduct->comments }}
                                        </div>
                                    @endif
                                </td>
                                <td>{{ crm_money($quoteProduct->price ?? null, $quoteProduct->currency) }}</td>
                                <td>{{ $quoteProduct->quantity }}</td>
                                <td>{{ crm_money($quoteProduct->tax_amount ?? null, $quoteProduct->currency) }}</td>
                                <td>
                                    @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\lineAmount($quoteProduct))
                                        <span data-toggle="tooltip" data-placement="top" title="Error with amount" class="text-danger">
                                    {{ crm_money($quoteProduct->amount ?? null, $quoteProduct->currency) }}
                                    </span>
                                    @else
                                        {{ crm_money($quoteProduct->amount ?? null, $quoteProduct->currency) }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.sub_total')) }}</strong></td>
                            <td>
                                @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal($quote))
                                    <span data-toggle="tooltip" data-placement="top" title="Error with sub total" class="text-danger">
                                     {{ crm_money($quote->subtotal, $quote->currency) }}
                                    </span>
                                @else
                                    {{ crm_money($quote->subtotal, $quote->currency) }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.discount')) }}</strong></td>
                            <td>{{ crm_money($quote->discount, $quote->currency) }}</td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.tax')) }}</strong></td>
                            <td>
                                @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\tax($quote))
                                    <span data-toggle="tooltip" data-placement="top" title="Error with tax" class="text-danger">
                                     {{ crm_money($quote->tax, $quote->currency) }}
                                    </span>
                                @else
                                    {{ crm_money($quote->tax, $quote->currency) }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.adjustment')) }}</strong></td>
                            <td>{{ crm_money($quote->adjustments, $quote->currency) }}</td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.total')) }}</strong></td>
                            <td>
                                @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total($quote))
                                    <span data-toggle="tooltip" data-placement="top" title="Error with total" class="text-danger">
                                    {{ crm_money($quote->total, $quote->currency) }}
                                    </span>
                                @else
                                    {{ crm_money($quote->total, $quote->currency) }}
                                @endif
                            </td>
                        </tr>
                        </tfoot>
                    </table>
                </div>
            </x-mary-card>
        </div>
        <div class="grid grid-cols-1 min-w-0">
            <livewire:crm-activity-tabs :model="$quote" />
        </div>
    </div>
</div>
