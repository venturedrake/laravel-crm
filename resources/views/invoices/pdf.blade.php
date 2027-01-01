@extends('laravel-crm::layouts.document')

@section('content')

    <table class="table table-sm table-items">
        <tbody>
            <tr>
                <td width="50%"> 
                    <h1>{{ strtoupper(__('laravel-crm::lang.invoice')) }}</h1>
                    <p>
                    @if($invoice->reference || ($invoice->xeroInvoice && $invoice->xeroInvoice->reference))
                        <p><strong>{{ ucfirst(__('laravel-crm::lang.reference')) }}</strong> {{ $invoice->xeroInvoice->reference ?? $invoice->reference }}<br />
                    @endif
                    @if($invoice->issue_date)
                        <strong>{{ ucfirst(__('laravel-crm::lang.invoice_date')) }}</strong> {{ $invoice->issue_date->format($dateFormat) }}<br />
                    @endif
                    <strong>{{ ucfirst(__('laravel-crm::lang.invoice_number')) }}</strong> {{ $invoice->xeroInvoice->number ?? $invoice->invoice_id   }}<br />
                    @if($invoice->due_date)
                        <strong>{{ ucfirst(__('laravel-crm::lang.due_date')) }}</strong> {{ $invoice->due_date->format($dateFormat) }}
                    @endif
                    </p>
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
                    @if($invoice->organization)
                        {{ $invoice->organization->name }}<br />
                    @endif
                    @isset($invoice->person)
                        {{ $invoice->person->name }}<br />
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
                    @if($contactDetails)
                        {!! nl2br(e($contactDetails)) !!}
                    @else
                        {{ $fromName }}
                    @endif
                </td>
            </tr>
        </tbody>
    </table>
    @if($invoice->description)
        <table class="table table-bordered table-sm table-items">
          <tbody>
            <tr>
                <td><h4>{{ ucfirst(__('laravel-crm::lang.description')) }}</h4>
                    {!! nl2br(e($invoice->description)) !!}</td>
            </tr>
          </tbody>  
        </table>
    @endif
    <table class="table table-bordered table-sm table-items">
        <thead>
        <tr>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.item')) }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.price')) }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.quantity')) }}</th>
            <th scope="col">{{ $taxName }}</th>
            <th scope="col">{{ ucfirst(__('laravel-crm::lang.amount')) }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach($invoice->invoiceLines->whereNotNull('product_id')->sortBy([['order', 'asc'], ['created_at', 'asc']]) as $invoiceLine)
            <tr>
                <td>
                    {{ $invoiceLine->displayName() }}
                    @if($invoiceLine->comments)
                        {{-- Block wrapper with a small top margin rather than a
                             second <br />, which added a whole empty line. --}}
                        <div style="margin-top: 4px">
                            <strong>{{ ucfirst(__('laravel-crm::lang.comments')) }}: </strong> <br />
                            {{ $invoiceLine->comments }}
                        </div>
                    @endif
                </td>
                <td>{{ crm_money($invoiceLine->price ?? null, $invoiceLine->currency) }}</td>
                <td>{{ $invoiceLine->quantity }}</td>
                <td>{{ crm_money($invoiceLine->tax_amount ?? null, $invoiceLine->currency) }}</td>
                <td>{{ crm_money($invoiceLine->amount ?? null, $invoiceLine->currency) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
        <tr>
            <td></td>
            <td></td>
            <td></td>
            <td><strong>{{ ucfirst(__('laravel-crm::lang.sub_total')) }}</strong></td>
            <td>{{ crm_money($invoice->subtotal, $invoice->currency) }}</td>
        </tr>
        @if($invoice->discount > 0)
            <tr>
                <td></td>
                <td></td>
                <td></td>
                <td><strong>{{ ucfirst(__('laravel-crm::lang.discount')) }}</strong></td>
                <td>{{ crm_money($invoice->discount, $invoice->currency) }}</td>
            </tr>
        @endif
        <tr>
            <td></td>
            <td></td>
            <td></td>
            <td><strong>{{ $taxName }}</strong></td>
            <td>{{ crm_money($invoice->tax, $invoice->currency) }}</td>
        </tr>
        {{--<tr>
            <td></td>
            <td></td>
            <td></td>
            <td><strong>{{ ucfirst(__('laravel-crm::lang.adjustment')) }}</strong></td>
            <td>{{ crm_money($invoice->adjustments, $invoice->currency) }}</td>
         
        </tr>--}}
        <tr>
            <td></td>
            <td></td>
            <td></td>
            <td><strong>{{ ucfirst(__('laravel-crm::lang.total')) }}</strong></td>
            <td>{{ crm_money($invoice->total, $invoice->currency) }}</td>
        </tr>
        @if($invoice->hasPayment())
            <tr>
                <td></td>
                <td></td>
                <td></td>
                <td><strong>{{ ucfirst(__('laravel-crm::lang.amount_paid')) }}</strong></td>
                <td>{{ crm_money($invoice->amount_paid, $invoice->currency) }}</td>
            </tr>
            <tr>
                <td></td>
                <td></td>
                <td></td>
                <td><strong>{{ ucfirst(__('laravel-crm::lang.balance_due')) }}</strong></td>
                <td>{{ crm_money($invoice->balanceDue(), $invoice->currency) }}</td>
            </tr>
        @endif
        </tfoot>
    </table>
    @if($paymentInstructions)
        <table class="table table-bordered table-sm table-items">
            <tbody>
            <tr>
                <td>
                    <h4>{{ ucfirst(__('laravel-crm::lang.payment')) }}</h4>
                    {!! nl2br(e($paymentInstructions)) !!}
                </td>
            </tr>
            </tbody>
        </table>
    @endif
    @if($invoice->terms)
        <table class="table table-bordered table-sm table-items">
            <tbody>
            <tr>
                <td>
                    <h4>{{ ucfirst(__('laravel-crm::lang.terms')) }}</h4>
                    {!! nl2br(e($invoice->terms)) !!}
                </td>
            </tr>
            </tbody>
        </table>
    @endif
@endsection
