@extends('laravel-crm::pdfs.modern._layout')

@section('modernContent')
    <table class="modern-header">
        <tr>
            <td width="60%">
                @if($logo)
                    <img class="modern-brand-logo" src="{{ str_starts_with($logo, 'data:') ? $logo : asset('storage/'.$logo) }}" alt="" />
                @endif
                @if(! $logo && $fromName)
                    <div class="modern-brand-name">{{ $fromName }}</div>
                @endif
            </td>
            <td width="40%" style="text-align: right">
                <span class="modern-pill">{{ __('laravel-crm::lang.purchase_order') }}</span>
            </td>
        </tr>
    </table>

    <hr class="modern-hair" />

    <table class="modern-meta modern-block">
        <tr>
            <td class="modern-meta-label">{{ ucfirst(__('laravel-crm::lang.purchase_order_number')) }}</td>
            <td>{{ $purchaseOrder->xeroPurchaseOrder->number ?? $purchaseOrder->purchase_order_id }}</td>
        </tr>
        <tr>
            <td class="modern-meta-label">{{ ucfirst(__('laravel-crm::lang.purchase_order_date')) }}</td>
            <td>{{ $purchaseOrder->issue_date?->format($dateFormat) }}</td>
        </tr>
        @if($purchaseOrder->delivery_date)
            <tr>
                <td class="modern-meta-label">{{ ucfirst(__('laravel-crm::lang.delivery_date')) }}</td>
                <td>{{ $purchaseOrder->delivery_date->format($dateFormat) }}</td>
            </tr>
        @endif
        @if($purchaseOrder->reference || ($purchaseOrder->xeroPurchaseOrder && $purchaseOrder->xeroPurchaseOrder->reference))
            <tr>
                <td class="modern-meta-label">{{ ucfirst(__('laravel-crm::lang.reference')) }}</td>
                <td>{{ $purchaseOrder->xeroPurchaseOrder->reference ?? $purchaseOrder->reference }}</td>
            </tr>
        @endif
    </table>

    <table class="modern-parties modern-block">
        <tr>
            <td>
                <div class="modern-party-heading">{{ ucfirst(__('laravel-crm::lang.supplier')) }}</div>
                <div class="modern-party-body">
                    @if($purchaseOrder->organization)
                        {{ $purchaseOrder->organization->name }}<br />
                    @endif
                    @isset($purchaseOrder->person)
                        {{ $purchaseOrder->person->name }}<br />
                    @endisset
                    @if(isset($organization_address))
                        @if($organization_address->line1){{ $organization_address->line1 }}<br />@endif
                        @if($organization_address->line2){{ $organization_address->line2 }}<br />@endif
                        @if($organization_address->line3){{ $organization_address->line3 }}<br />@endif
                        @if($organization_address->city || $organization_address->state || $organization_address->code)
                            {{ $organization_address->city }} {{ $organization_address->state }} {{ $organization_address->code }}<br />
                        @endif
                        {{ $organization_address->country }}
                    @elseif($address)
                        @if($address->line1){{ $address->line1 }}<br />@endif
                        @if($address->line2){{ $address->line2 }}<br />@endif
                        @if($address->line3){{ $address->line3 }}<br />@endif
                        @if($address->city || $address->state || $address->code)
                            {{ $address->city }} {{ $address->state }} {{ $address->code }}<br />
                        @endif
                        {{ $address->country }}
                    @endif
                </div>
            </td>
            <td>
                <div class="modern-party-heading">{{ ucfirst(__('laravel-crm::lang.delivery_details')) }}</div>
                <div class="modern-party-body">
                    {{ $fromName }}<br />
                    @if($purchaseOrder->delivery_type == 'pickup')
                        {{ strtoupper(__('laravel-crm::lang.pickup')) }}
                    @elseif($purchaseOrder->address)
                        @if($purchaseOrder->address->line1){{ $purchaseOrder->address->line1 }}<br />@endif
                        @if($purchaseOrder->address->line2){{ $purchaseOrder->address->line2 }}<br />@endif
                        @if($purchaseOrder->address->line3){{ $purchaseOrder->address->line3 }}<br />@endif
                        @if($purchaseOrder->address->city || $purchaseOrder->address->state || $purchaseOrder->address->code)
                            {{ $purchaseOrder->address->city }} {{ $purchaseOrder->address->state }} {{ $purchaseOrder->address->code }}<br />
                        @endif
                        {{ $purchaseOrder->address->country }}
                        @if($purchaseOrder->address->contact)
                            <br /><strong>{{ ucfirst(__('laravel-crm::lang.delivery_contact')) }}:</strong> {{ $purchaseOrder->address->contact }}
                        @endif
                        @if($purchaseOrder->address->phone)
                            <br /><strong>{{ ucfirst(__('laravel-crm::lang.delivery_phone')) }}:</strong> {{ $purchaseOrder->address->phone }}
                        @endif
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <table class="modern-items">
        <thead>
            <tr>
                <th>{{ ucfirst(__('laravel-crm::lang.item')) }}</th>
                <th class="modern-num">{{ ucfirst(__('laravel-crm::lang.price')) }}</th>
                <th class="modern-num">{{ ucfirst(__('laravel-crm::lang.quantity')) }}</th>
                <th class="modern-num">{{ $taxName }}</th>
                <th class="modern-num">{{ ucfirst(__('laravel-crm::lang.amount')) }}</th>
                <th>{{ ucfirst(__('laravel-crm::lang.comments')) }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($purchaseOrder->purchaseOrderLines->whereNotNull('product_id')->sortBy([['order', 'asc'], ['created_at', 'asc']]) as $purchaseOrderLine)
                <tr>
                    <td>{{ $purchaseOrderLine->displayName() }}</td>
                    <td class="modern-num">{{ crm_money($purchaseOrderLine->price ?? null, $purchaseOrderLine->currency) }}</td>
                    <td class="modern-num">{{ $purchaseOrderLine->quantity }}</td>
                    <td class="modern-num">{{ crm_money($purchaseOrderLine->tax_amount ?? null, $purchaseOrderLine->currency) }}</td>
                    <td class="modern-num">{{ crm_money($purchaseOrderLine->amount ?? null, $purchaseOrderLine->currency) }}</td>
                    <td>{{ $purchaseOrderLine->comments }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="modern-totals-wrap">
        <table>
            <tr>
                <td class="modern-totals-spacer"></td>
                <td class="modern-totals">
                    <table>
                        <tr>
                            <td class="modern-totals-label">{{ ucfirst(__('laravel-crm::lang.sub_total')) }}</td>
                            <td class="modern-totals-value">{{ crm_money($purchaseOrder->subtotal, $purchaseOrder->currency) }}</td>
                        </tr>
                        @if($purchaseOrder->discount > 0)
                            <tr>
                                <td class="modern-totals-label">{{ ucfirst(__('laravel-crm::lang.discount')) }}</td>
                                <td class="modern-totals-value">{{ crm_money($purchaseOrder->discount, $purchaseOrder->currency) }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="modern-totals-label">{{ $taxName }}</td>
                            <td class="modern-totals-value">{{ crm_money($purchaseOrder->tax, $purchaseOrder->currency) }}</td>
                        </tr>
                        <tr class="modern-totals-final">
                            <td class="modern-totals-label">{{ ucfirst(__('laravel-crm::lang.total')) }}</td>
                            <td class="modern-totals-value">{{ crm_money($purchaseOrder->total, $purchaseOrder->currency) }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    @if($purchaseOrder->delivery_instructions)
        <div class="modern-note modern-block">
            <div class="modern-note-heading">{{ ucfirst(__('laravel-crm::lang.delivery_instructions')) }}</div>
            <div class="modern-note-body">{!! nl2br(e($purchaseOrder->delivery_instructions)) !!}</div>
        </div>
    @endif

    @if($purchaseOrder->terms)
        <div class="modern-note modern-block">
            <div class="modern-note-heading">{{ ucfirst(__('laravel-crm::lang.terms')) }}</div>
            <div class="modern-note-body">{!! nl2br(e($purchaseOrder->terms)) !!}</div>
        </div>
    @endif
@endsection
