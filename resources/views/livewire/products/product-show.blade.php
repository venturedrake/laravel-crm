<div class="crm-content">
    {{-- HEADER --}}
    <x-crm-header :title="$product->name" class="mb-5 wrap-anywhere" progress-indicator >
        <x-slot:actions>
            <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.back_to_products')) }}" link="{{ url(route('laravel-crm.products.index')) }}" icon="fas.angle-double-left" class="btn-sm btn-outline" responsive />
            |
            @can('edit crm products')
                <x-mary-button link="{{ url(route('laravel-crm.products.edit', $product)) }}" icon="o-pencil-square" class="btn-sm btn-square btn-outline" responsive />
            @endcan
            @can('delete crm products')
                <x-mary-button onclick="modalDeleteProduct{{ $product->id }}.showModal()" icon="o-trash" class="btn-sm btn-square btn-error text-white" spinner />
                <x-crm-delete-confirm model="product" id="{{ $product->id }}" />
            @endcan
        </x-slot:actions>
    </x-crm-header>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
        <div class="grid grid-cols-1 gap-y-5 min-w-0">
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" shadow separator>
                <div class="grid gap-y-3">
                    <div class="flex flex-row gap-5">
                        <strong>{{ strtoupper(__('laravel-crm::lang.sku')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->code }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.barcode')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->barcode }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.purchase_account')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->purchase_account }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.sales_account')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->sales_account }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.unit')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->unit }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.tax_rate')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->taxRate->name ?? null }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.tax_rate_percent')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->tax_rate ?? $product->taxRate->rate ?? 0 }}%
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.category')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->productCategory->name ?? null }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.description')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        {{ $product->description }}
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucwords(__('laravel-crm::lang.integrations')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if($product->xeroItem)<x-crm-xero-icon />@endif
                        </span>
                    </div>
                    <div class="flex flex-row gap-5">
                        <strong>{{ ucfirst(__('laravel-crm::lang.owner')) }}</strong>
                        <span class="min-w-0 wrap-anywhere">
                        @if( $product->ownerUser)<a href="{{ route('laravel-crm.users.show', $product->ownerUser) }}" class="link link-hover link-primary">{{ $product->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                        </span>
                    </div>
                    <x-crm-custom-field-values :model="$product" />
                </div>
            </x-mary-card>
            <x-crm-custom-field-values :model="$product" :group="true" />
        </div>
        <div class="grid grid-cols-1 gap-y-5 min-w-0">
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.prices')) }}" shadow separator>
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead>
                        <tr>
                            <th class="px-0 pt-0">{{ ucwords(__('laravel-crm::lang.unit_price')) }}</th>
                           {{-- <th class="px-0 pt-0">{{ ucfirst(__('laravel-crm::lang.cost_per_unit')) }}</th>
                            <th class="px-0 pt-0">{{ ucfirst(__('laravel-crm::lang.direct_cost')) }}</th>--}}
                            <th class="px-0 pt-0">{{ ucfirst(__('laravel-crm::lang.currency')) }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($product->productPrices as $productPrice)
                            <tr>
                                <td class="px-0">{{ crm_money($productPrice->unit_price ?? null, $productPrice->currency) }}</td>
                                {{-- <td>{{ crm_money($productPrice->cost_per_unit ?? null, $productPrice->cost_per_unit) }}</td>
                                 <td>{{ crm_money($productPrice->direct_cost ?? null, $productPrice->direct_cost) }}</td>--}}
                                <td class="px-0">{{ $productPrice->currency }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </x-mary-card>
            @php($defaultPrice = $product->getPrimaryPrice())
            <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.variations')) }}" shadow separator>
                @if($product->productVariations->isEmpty())
                    <p class="text-base-content/60">{{ ucfirst(__('laravel-crm::lang.no_variations')) }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="table">
                            <thead>
                            <tr>
                                <th class="px-0 pt-0">{{ ucfirst(__('laravel-crm::lang.name')) }}</th>
                                <th class="pt-0">{{ strtoupper(__('laravel-crm::lang.sku')) }}</th>
                                <th class="pt-0">{{ ucfirst(__('laravel-crm::lang.barcode')) }}</th>
                                <th class="pt-0">{{ ucwords(__('laravel-crm::lang.unit_price')) }}</th>
                                <th class="px-0 pt-0 text-right">{{ ucfirst(__('laravel-crm::lang.active')) }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($product->productVariations as $variation)
                                @php($variationPrice = $variation->priceFor($defaultPrice->currency ?? null))
                                <tr wire:key="variation-{{ $variation->id }}">
                                    <td class="px-0">{{ $variation->name }}</td>
                                    <td>{{ $variation->code }}</td>
                                    <td>{{ $variation->barcode }}</td>
                                    <td>
                                        @if($variationPrice)
                                            {{ crm_money($variationPrice->unit_price, $variationPrice->currency) }}
                                        @elseif($defaultPrice)
                                            <span class="text-base-content/50" title="{{ ucfirst(__('laravel-crm::lang.variation_price_fallback')) }}">{{ crm_money($defaultPrice->unit_price, $defaultPrice->currency) }}</span>
                                        @else
                                            <span class="text-base-content/50">&mdash;</span>
                                        @endif
                                    </td>
                                    <td class="px-0 text-right">
                                        @if($variation->active)
                                            <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.yes')) }}" class="badge-success badge-sm text-white" />
                                        @else
                                            <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.no')) }}" class="badge-ghost badge-sm" />
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="mt-3 text-sm text-base-content/60">{{ ucfirst(__('laravel-crm::lang.variation_price_fallback')) }}</p>
                @endif
            </x-mary-card>
            {{--@can('view crm deals')
                <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.deals')) }}" shadow separator>
                    
                </x-mary-card>
            @endcan--}}
        </div>
    </div>
</div>
