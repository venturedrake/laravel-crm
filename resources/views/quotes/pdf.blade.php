@extends('laravel-crm::layouts.document')

@section('content')

    <table class="table table-sm table-items">
        <tbody>
            <tr>
                <td width="50%"> 
                    <h1>{{ strtoupper(__('laravel-crm::lang.quote')) }}</h1>
                    @if($quote->reference || $quote->issue_at || $quote->expire_at || $quote->quote_id)
                        <p>
                    @endif
                        @if($quote->quote_id)
                            <strong>{{ ucfirst(__('laravel-crm::lang.number')) }}</strong> {{ $quote->quote_id }}<br />
                        @endif
                        @if($quote->reference)
                            <strong>{{ ucfirst(__('laravel-crm::lang.reference')) }}</strong> {{ $quote->reference }}<br />
                        @endif
                        @if($quote->issue_at)
                            <strong>{{ ucfirst(__('laravel-crm::lang.issue_date')) }}</strong> {{ $quote->issue_at->format($dateFormat) }}<br />
                        @endif
                        @if($quote->expire_at)
                            <strong>{{ ucfirst(__('laravel-crm::lang.expiry_date')) }}</strong>  {{ $quote->expire_at->format($dateFormat) }}
                        @endif
                    @if($quote->reference || $quote->issue_at || $quote->expire_at)
                        </p>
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
                    <strong>{{ ucfirst(__('laravel-crm::lang.issued_to')) }}</strong><br />
                    {{ $quote->organization->name ?? $quote->organization->person->name ?? null }}<br />
                    @isset($quote->person)
                    {{ $quote->person->name }}<br />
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
    @if($quote->description)
        <table class="table table-bordered table-sm table-items">
          <tbody>
            <tr>
                <td><h4>{{ ucfirst(__('laravel-crm::lang.description')) }}</h4>
                    {!! nl2br(e($quote->description)) !!}</td>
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
        @foreach($quote->quoteProducts->whereNotNull('product_id')->sortBy([['order', 'asc'], ['created_at', 'asc']]) as $quoteProduct)
            <tr>
                <td>{{ $quoteProduct->displayName() }}</td>
                <td>{{ crm_money($quoteProduct->price ?? null, $quoteProduct->currency) }}</td>
                <td>{{ $quoteProduct->quantity }}</td>
                <td>{{ crm_money($quoteProduct->amount ?? null, $quoteProduct->currency) }}</td>
                <td>{{ $quoteProduct->comments }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
        <tr> 
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.sub_total')) }}</td>
            <td>{{ crm_money($quote->subtotal, $quote->currency) }}</td>
            <td></td>
        </tr>
        @if($quote->discount > 0)
            <tr>
                <td></td>
                <td></td>
                <td class="strong">{{ ucfirst(__('laravel-crm::lang.discount')) }}</td>
                <td>{{ crm_money($quote->discount, $quote->currency) }}</td>
                <td></td>
            </tr>
        @endif
        <tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.tax')) }}</td>
            <td>{{ crm_money($quote->tax, $quote->currency) }}</td>
            <td></td>
        </tr>
        {{--<tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.adjustment')) }}</td>
            <td>{{ crm_money($quote->adjustments, $quote->currency) }}</td>
            <td></td>
        </tr>--}}
        <tr>
            <td></td>
            <td></td>
            <td class="strong">{{ ucfirst(__('laravel-crm::lang.total')) }}</td>
            <td>{{ crm_money($quote->total, $quote->currency) }}</td>
            <td></td>
        </tr>
        </tfoot>
    </table>
    @if($quote->terms)
        <table class="table table-bordered table-sm table-items">
            <tbody>
            <tr>
                <td>
                    <h4>{{ ucfirst(__('laravel-crm::lang.terms')) }}</h4>
                    {!! nl2br(e($quote->terms)) !!}
                </td>
            </tr>
            </tbody>
        </table>
    @endif
@endsection
