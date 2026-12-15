@extends('laravel-crm::layouts.document')

@section('content')

    <table class="table table-sm table-items">
        <tbody>
            <tr>
                <td width="50%"> 
                    <h1>{{ strtoupper(__('laravel-crm::lang.order')) }}</h1>
                    @if($order->order_id)
                        <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong> {{ $order->order_id }}<br />
                    @endif
                    @if($order->reference)
                        <p><strong>{{ ucfirst(__('laravel-crm::lang.reference')) }}</strong> {{ $order->reference }}</p>
                    @endif
                </td>
                <td width="50%" style="text-align: right">
                    @if($logo)
                        <img src="{{ str_starts_with($logo, 'data:') ? $logo : asset('storage/'.$logo) }}" style="max-height: 105px; max-width: 350px; margin-top: 24px" />
                    @endif
                </td>
            </tr>
            <tr>
                <td>
                    <strong>{{ ucfirst(__('laravel-crm::lang.to')) }}</strong><br />
                    {{ $order->organization->name ?? $order->organization->person->name ?? null }}<br />
                    @isset($order->person)
                        {{ $order->person->name }}<br />
                    @endisset
                    @if(isset($organization_address))
                        @if($organization_address->line1)
                            {{ $organization_address->line1 }}<br />
                        @endif
                        @if($organization_address->line2)
                            {{ $organization_address->line2 }}<br />
                        @endif
                        @if($organization_address->line3)
                            {{ $organization_address->line3 }}<br />
                        @endif
                        @if($organization_address->city || $organization_address->state || $organization_address->code)
                            {{ $organization_address->city }} {{ $organization_address->state }} {{ $organization_address->code }}<br />
                        @endif
                        {{ $organization_address->country }}
                    @elseif($address)
                        @if($address->line1)
                            {{ $address->line1 }}<br />
                        @endif
                        @if($address->line2)
                            {{ $address->line2 }}<br />
                        @endif
                        @if($address->line3)
                            {{ $address->line3 }}<br />
                        @endif
                        @if($address->city || $address->state || $address->code)
                            {{ $address->city }} {{ $address->state }} {{ $address->code }}<br />
                        @endif
                        {{ $address->country }}
                    @endif
                </td>
                
                <td>
                    <strong>{{ ucfirst(__('laravel-crm::lang.from')) }}</strong><br />
                    {{ $fromName }}<br />
                    {{-- 19-21 South Steyne<br />
                     MANLY NSW 2095<br />
                     Australia--}}
                </td>
            </tr>
        </tbody>
    </table>
    @if($order->description)
        <table class="table table-bordered table-sm table-items">
          <tbody>
            <tr>
                <td><h4>{{ ucfirst(__('laravel-crm::lang.description')) }}</h4>
                    {!! nl2br(e($order->description)) !!}</td>
            </tr>
          </tbody>  
        </table>
    @endif
    <table class="table table-bordered table-sm table-items">
        <thead>
        <tr>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.item')) }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.price')) }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.qty')) }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.amount')) }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.comments')) }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach($order->orderProducts->whereNotNull('product_id')->sortBy([['order', 'asc'], ['created_at', 'asc']]) as $orderProduct)
            <tr>
                <td>{{ $orderProduct->displayName() }}</td>
                <td>{{ crm_money($orderProduct->price ?? null, $orderProduct->currency) }}</td>
                <td>{{ $orderProduct->quantity }}</td>
                <td>{{ crm_money($orderProduct->amount ?? null, $orderProduct->currency) }}</td>
                <td>{{ $orderProduct->comments }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
        <tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.sub_total')) }}</td>
            <td>{{ crm_money($order->subtotal, $order->currency) }}</td>
            <td></td>
        </tr>
        @if($order->discount > 0)
            <tr>
                <td></td>
                <td></td>
                <td class="strong">{{ ucfirst(__('laravel-crm::lang.discount')) }}</td>
                <td>{{ crm_money($order->discount, $order->currency) }}</td>
                <td></td>
            </tr>
        @endif
        <tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.tax')) }}</td>
            <td>{{ crm_money($order->tax, $order->currency) }}</td>
            <td></td>
        </tr>
        {{--<tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.adjustment')) }}</td>
            <td>{{ crm_money($order->adjustments, $order->currency) }}</td>
            <td></td>
        </tr>--}}
        <tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.total')) }}</td>
            <td>{{ crm_money($order->total, $order->currency) }}</td>
            <td></td>
        </tr>
        </tfoot>
    </table>
    @if($order->terms)
        <table class="table table-bordered table-sm table-items">
            <tbody>
            <tr>
                <td>
                    <h4>{{ ucfirst(__('laravel-crm::lang.terms')) }}</h4>
                    {!! nl2br(e($order->terms)) !!}
                </td>
            </tr>
            </tbody>
        </table>
    @endif
@endsection
