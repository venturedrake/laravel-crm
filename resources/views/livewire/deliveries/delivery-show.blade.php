<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header :title="$delivery->title" class="mb-5 wrap-anywhere" progress-indicator >
        <x-slot:badges>
            @if($delivery->pipelineStage)
                <x-mary-badge :value="$delivery->pipelineStage->name" class="badge badge-neutral text-white" />
            @endif
        </x-slot:badges>
        
        {{-- ACTIONS --}}
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_deliveries')) }}" link="{{ url(route('laravel-crm.deliveries.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive /> |
            @can('view crm deliveries')
                <x-crm-pdf-preview-button :url="url(route('laravel-crm.deliveries.preview', $delivery))" :download-url="url(route('laravel-crm.deliveries.download', $delivery))" :title="$delivery->title" />
                <x-mary-button icon="o-arrow-down-tray" link="{{ url(route('laravel-crm.deliveries.download', $delivery)) }}" no-wire-navigate class="btn-sm btn-square btn-outline" />
            @endcan
            | <livewire:crm-activity-menu /> |
            @can('edit crm deliveries')
                <x-mary-button link="{{ url(route('laravel-crm.deliveries.edit', $delivery)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @endcan
            @can('delete crm deliveries')
                <x-mary-button onclick="modalDeleteDelivery{{ $delivery->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="delivery" id="{{ $delivery->id }}" />           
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
                        {{ $delivery->created_at->diffForHumans() }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $delivery->delivery_id }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.reference')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $delivery->order->reference ?? null }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucwords(\VentureDrake\LaravelCrm\Support\DeliveryOptions::expectedLabel()) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $delivery->delivery_expected ? $delivery->delivery_expected->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null }}
                        </span>
                    </div>
                    @if(\VentureDrake\LaravelCrm\Support\DeliveryOptions::showsDeliveredOn())
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucwords(__('laravel-crm::lang.delivered_on')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $delivery->delivered_on ? $delivery->delivered_on->format(app('laravel-crm.settings')->get('date_format', 'Y-m-d')) : null }}
                        </span>
                    </div>
                    @endif
                    @hasordersenabled
                    @if($delivery->order)
                        <div class="flex flex-row gap-5">
                            <strong>{{ ucfirst(__('laravel-crm::lang.order')) }}</strong>
                            <span class="min-w-0 wrap-anywhere">
                                @if($delivery->order->trashed())
                                    {{ $delivery->order->order_id }} <x-mary-badge :value="__('laravel-crm::lang.deleted')" class="badge-ghost badge-sm" />
                                @else
                                    <a href="{{ route('laravel-crm.orders.show', $delivery->order) }}" class="link link-hover link-primary">{{ $delivery->order->order_id }}</a>
                                @endif
                            </span>
                        </div>
                    @endif
                    @endhasordersenabled
                    @if($this->address)
                        <div class="flex flex-row gap-5">
                            <strong>{{ ($this->address->addressType) ? ucfirst($this->address->addressType->name).' ' : null }}{{ ucfirst(__('laravel-crm::lang.address')) }}</strong>
                            <span class="min-w-0 wrap-anywhere">
                               {{ \VentureDrake\LaravelCrm\Http\Helpers\AddressLine\addressSingleLine($this->address) }}
                            </span>
                        </div>
                    @endif
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if( $delivery->ownerUser)<a href="{{ route('laravel-crm.users.show', $delivery->ownerUser) }}" class="link link-hover link-primary">{{ $delivery->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                </div>
            </x-mary-card>
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.delivery_items')) }} ({{ $delivery->deliveryProducts->count() }})" shadow separator>
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead>
                        <tr>
                            <th scope="col" class="px-0">{{ ucfirst(__('laravel-crm::lang.item')) }}</th>
                            <th scope="col" class="text-center w-30">{{ ucfirst(__('laravel-crm::lang.quantity')) }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($delivery->deliveryProducts()->with(['orderProduct.product', 'orderProduct.productVariation'])->whereNotNull('order_product_id')->orderBy('order', 'asc')->orderBy('created_at', 'asc')->get() as $deliveryProduct)
                            <tr>
                                <td class="px-0">
                                    {{ $deliveryProduct->displayName() }}
                                    @if($deliveryProduct->displayCode())
                                        <br /><small>{{ $deliveryProduct->displayCode() }}</small>
                                    @endif
                                </td>
                                <td class="text-center w-30">{{ $deliveryProduct->quantity }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </x-mary-card>
        </div>
        <div class="grid grid-cols-1 min-w-0">
            <livewire:crm-activity-tabs :model="$delivery" />
        </div>
    </div>
</div>
