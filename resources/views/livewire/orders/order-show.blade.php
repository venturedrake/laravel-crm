<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header :title="$order->title" class="mb-5 wrap-anywhere" progress-indicator >
        <x-slot:badges>
            @if($order->pipelineStage)
                <x-mary-badge :value="$order->pipelineStage->name" class="badge badge-neutral text-white" />
            @endif
        </x-slot:badges>
        
        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_orders')) }}" link="{{ url(route('laravel-crm.orders.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive /> |
                @php 
                    (! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal($order)) ? $subTotalError = true : $subTotalError = false;
                    (! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\tax($order)) ? $taxError = true : $taxError = false;
                    (! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total($order)) ? $totalError = true : $totalError = false;
                @endphp
                @can('edit crm orders')
                    @if($subTotalError || $taxError || $totalError)
                        <x-mary-button link="{{ url(route('laravel-crm.orders.edit', $order)) }}" class="btn-sm btn-warning" label="Error with order, check amounts" />
                    @else
                        @if(! $order->deliveryComplete())
                            @haspurchaseordersenabled
                            <x-mary-button link="{{ route('laravel-crm.purchase-orders.create',['model' => 'order', 'id' => $order->id]) }}" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.purchase')) }}" />
                            @endhaspurchaseordersenabled
                        @endif
                        @if(! $order->invoiceComplete())
                            @hasinvoicesenabled
                            <x-mary-button link="{{ route('laravel-crm.invoices.create',['model' => 'order', 'id' => $order->id]) }}" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.invoice')) }}" />
                            @endhasinvoicesenabled
                        @endif
                        @if(! $order->deliveryComplete())
                            @hasdeliveriesenabled
                            <x-mary-button link="{{ route('laravel-crm.deliveries.create',['model' => 'order', 'id' => $order->id]) }}" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.delivery')) }}" />
                            @endhasdeliveriesenabled
                        @endif
                    @endif
                @endcan
             @can('view crm orders')
                @if(! $subTotalError && ! $taxError && ! $totalError)
                    <x-crm-pdf-preview-button :url="url(route('laravel-crm.orders.preview', $order))" :download-url="url(route('laravel-crm.orders.download', $order))" :title="$order->title" />
                    <x-mary-button icon="o-arrow-down-tray" link="{{ url(route('laravel-crm.orders.download', $order)) }}" no-wire-navigate class="btn-sm btn-square btn-outline" />
                @endif
            @endcan
            | <livewire:crm-activity-menu /> |
            @can('edit crm orders')
                <x-mary-button link="{{ url(route('laravel-crm.orders.edit', $order)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @endcan
            @can('delete', $order)
                <x-mary-button onclick="modalDeleteOrder{{ $order->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="order" id="{{ $order->id }}" />
            @elsecan('delete crm orders')
                <span class="tooltip tooltip-left" data-tip="{{ $order->deleteBlockedReason() }}">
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
                        {{ $order->created_at->diffForHumans() }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $order->order_id }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.reference')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $order->reference }}
                        </span>
                    </div>
                    @hasquotesenabled
                    @if($order->quote)
                        <div class="flex flex-row gap-5">
                            <strong>{{ ucfirst(__('laravel-crm::lang.quote')) }}</strong>
                            <span class="min-w-0 wrap-anywhere">
                                @if($order->quote->trashed())
                                    {{ $order->quote->quote_id }} <x-mary-badge :value="__('laravel-crm::lang.deleted')" class="badge-ghost badge-sm" />
                                @else
                                    <a href="{{ route('laravel-crm.quotes.show', $order->quote) }}" class="link link-hover link-primary">{{ $order->quote->quote_id }}</a>
                                @endif
                            </span>
                        </div>
                    @endif
                    @endhasquotesenabled
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.description')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $order->description }}
                        </span>
                    </div>
                    @foreach($order->addresses as $address)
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
                        @foreach($order->labels as $label)
                                <x-mary-badge :value="$label->name" class="badge-sm text-white" :style="'border-color: #'.$label->hex.'; background-color: #'.$label->hex" />
                            @endforeach
                    </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if( $order->ownerUser)<a href="{{ route('laravel-crm.users.show', $order->ownerUser) }}" class="link link-hover link-primary">{{ $order->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                    <x-crm-custom-field-values :model="$order" />
                </div>
            </x-mary-card>
            <x-crm-custom-field-values :model="$order" :group="true" />
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.contact')) }}" shadow separator>
                <div class="grid gap-y-5">
                    <div class="flex flex-row gap-5">
                        <x-mary-icon name="fas.user-circle" />
                        <span class="min-w-0 wrap-anywhere">
                            <x-crm-record-link :record="$order->personWithTrashed" route="laravel-crm.people.show" :label="$order->personWithTrashed?->name" class="link link-hover link-primary" />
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
                            <x-crm-record-link :record="$order->organizationWithTrashed" route="laravel-crm.organizations.show" :label="$order->organizationWithTrashed?->name" />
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
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.order_items')) }} ({{ $order->orderProducts->count() }})" shadow separator>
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
                        @foreach($order->orderProducts()->with(['product', 'productVariation'])->whereNotNull('product_id')->orderBy('order', 'asc')->orderBy('created_at', 'asc')->get() as $orderProduct)
                            <tr class="align-baseline">
                                <td class="px-0">
                                    {{ $orderProduct->displayName() }}
                                    @if($orderProduct->displayCode())
                                        <br /><small>{{ $orderProduct->displayCode() }}</small>
                                    @endif
                                    {{-- Inside the item cell, as on the PDF - in a row of its own it read as a separate line. --}}
                                    @if($orderProduct->comments)
                                        <div class="mt-2 text-sm text-base-content/70">
                                            <span class="font-semibold">{{ ucfirst(__('laravel-crm::lang.comments')) }}:</span>
                                            {{ $orderProduct->comments }}
                                        </div>
                                    @endif
                                </td>
                                <td>{{ crm_money($orderProduct->price ?? null, $orderProduct->currency) }}</td>
                                <td>{{ $orderProduct->quantity }}</td>
                                <td>{{ crm_money($orderProduct->tax_amount ?? null, $orderProduct->currency) }}</td>
                                <td>
                                    @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\lineAmount($orderProduct))
                                        <span data-toggle="tooltip" data-placement="top" title="Error with amount" class="text-danger">
                                    {{ crm_money($orderProduct->amount ?? null, $orderProduct->currency) }}
                                    </span>
                                    @else
                                        {{ crm_money($orderProduct->amount ?? null, $orderProduct->currency) }}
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
                                @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\subTotal($order))
                                    <span data-toggle="tooltip" data-placement="top" title="Error with sub total" class="text-danger">
                                     {{ crm_money($order->subtotal, $order->currency) }}
                                    </span>
                                @else
                                    {{ crm_money($order->subtotal, $order->currency) }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.discount')) }}</strong></td>
                            <td>{{ crm_money($order->discount, $order->currency) }}</td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.tax')) }}</strong></td>
                            <td>
                                @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\tax($order))
                                    <span data-toggle="tooltip" data-placement="top" title="Error with tax" class="text-danger">
                                     {{ crm_money($order->tax, $order->currency) }}
                                    </span>
                                @else
                                    {{ crm_money($order->tax, $order->currency) }}
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.adjustment')) }}</strong></td>
                            <td>{{ crm_money($order->adjustments, $order->currency) }}</td>
                        </tr>
                        <tr>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td><strong>{{ ucfirst(__('laravel-crm::lang.total')) }}</strong></td>
                            <td>
                                @if(! \VentureDrake\LaravelCrm\Http\Helpers\CheckAmount\total($order))
                                    <span data-toggle="tooltip" data-placement="top" title="Error with total" class="text-danger">
                                    {{ crm_money($order->total, $order->currency) }}
                                    </span>
                                @else
                                    {{ crm_money($order->total, $order->currency) }}
                                @endif
                            </td>
                        </tr>
                        </tfoot>
                    </table>
                </div>
            </x-mary-card>
        </div>
        <div class="grid grid-cols-1 min-w-0">
            <livewire:crm-activity-tabs :model="$order" />
        </div>
    </div>
</div>
