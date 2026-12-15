@extends('laravel-crm::layouts.portal')

@section('content')

    <header>
        <nav class="navbar navbar-expand-md navbar-light bg-white shadow-sm fixed-top">
            <div class="container-fluid">
                <h1 class="navbar-brand mb-0" href="#">
                    {{ crm_money($invoice->total, $invoice->currency) }} <small>{{ $invoice->currency }}</small>
                    @if($invoice->fully_paid_at)
                        <small><span class="badge badge-success">{{ ucfirst(__('laravel-crm::lang.paid')) }}</span></small>
                    @elseif(! $invoice->fully_paid_at && $invoice->due_date->diffinDays() > 0  && $invoice->due_date >= \Carbon\Carbon::now()->timezone($timezone))
                        <small><span class="badge badge-secondary">{{ ucfirst(__('laravel-crm::lang.due_in')) }} {{ $invoice->due_date->diffForHumans(false, true) }} </span></small>
                    @elseif(! $invoice->fully_paid_at && $invoice->due_date->diffinDays() <= 0  && $invoice->due_date >= \Carbon\Carbon::now()->timezone($timezone))
                        <small><span class="badge badge-secondary">{{ ucfirst(__('laravel-crm::lang.due_tomorrow')) }}</span></small>
                    @elseif(! $invoice->fully_paid_at && $invoice->due_date->diffinDays() > 0  && $invoice->due_date < \Carbon\Carbon::now()->timezone($timezone))
                        <small><span class="badge badge-danger">{{ $invoice->due_date->diffForHumans(false, true) }} {{ ucfirst(__('laravel-crm::lang.overdue')) }} </span></small>
                    @endif
                </h1>
                <div class="collapse navbar-collapse" id="navbarSupportedContent">
                    <ul class="navbar-nav ml-auto">
                       {{--@if($invoice->fully_paid_at)
                            <div class="alert alert-success m-0" role="alert">
                                {{ ucfirst(__('laravel-crm::lang.you_have_paid_this_invoice')) }}.
                            </div>
                        @else
                            <li class="nav-item mr-2">
                                <form action="{{ url()->current() }}?signature={{ request()->input('signature') }}" method="POST" class="form-check-inline mr-0">
                                    {{ csrf_field() }}
                                    <x-form-input name="action" value="pay" type="hidden" />
                                    <button class="btn btn-outline-success" type="submit">{{ ucfirst(__('laravel-crm::lang.pay_now')) }}</button>
                                </form>
                            </li>
                        @endif--}}
                        <li class="nav-item">
                            <form action="{{ url()->current() }}?signature={{ request()->input('signature') }}&expires={{ request()->input('expires') }}" method="POST" class="form-check-inline mr-0">
                                {{ csrf_field() }}
                                <x-form-input name="action" value="download" type="hidden" />
                                <button class="btn btn-outline-secondary" type="submit"><span class="fa fa-download" aria-hidden="true"></span> {{ ucfirst(__('laravel-crm::lang.download')) }}</button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>
        </nav>
    </header>

    <main role="main" class="flex-shrink-0">
        <div class="container">
            <div class="row card shadow-sm mb-4">
                <div class="card-body p-0">
                    <div class="row">
                        <div class="col px-5 py-4">
                            <h1 class="card-title pricing-card-title py-4 m-0">{{ ucfirst(__('laravel-crm::lang.invoice')) }}</h1>
                        </div>
                        <div class="col px-5 py-4 text-right">
                            @if($logo)
                                <img src="{{ asset('storage/'.$logo) }}" height="80" />
                            @endif    
                        </div>
                    </div>
                    <hr class="m-0" />
                    <div class="row">
                        <div class="col px-5 py-4">
                            <div class="row py-1">
                                <div class="col-3">
                                    <strong>{{ ucfirst(__('laravel-crm::lang.to')) }}</strong>
                                </div>
                                <div class="col">
                                    @if($invoice->organization)
                                        {{ $invoice->organization->name }}<br />
                                        {{ $invoice->person->name ?? null }}<br />
                                    @else
                                        {{ $invoice->person->name ?? null }}<br />
                                    @endif
                                    @if(isset($organization_address))
                                        @if($organization_address->line2)
                                        {{ $organization_address->line1 }}<br />
                                        @endif
                                        @if($organization_address->line2)
                                            {{ $organization_address->line2 }}<br />
                                        @endif
                                        @if($organization_address->line3)
                                            {{ $organization_address->line3 }}<br />
                                        @endif
                                        @if($organization_address->city || $organization_address->state || $organization_address->postcode)
                                        {{ $organization_address->city }} {{ $organization_address->state }} {{ $organization_address->postcode }}<br />
                                        @endif
                                        {{ $organization_address->country }}
                                    @elseif($address)
                                        {{ $address->line1 }}<br />
                                        @if($address->line2)
                                            {{ $address->line2 }}<br />
                                        @endif
                                        @if($address->line3)
                                            {{ $address->line3 }}<br />
                                        @endif
                                        {{ $address->city }}<br />
                                        {{ $address->country }}
                                    @endif
                                </div>
                            </div>
                            @if($invoice->reference)
                            <div class="row py-1">
                                <div class="col-3">
                                    <strong>{{ ucfirst(__('laravel-crm::lang.invoice_number')) }}</strong>
                                </div>
                                <div class="col">
                                    {{ $invoice->invoice_id }}
                                </div>
                            </div>
                            @endif
                            @if($invoice->issue_date)
                            <div class="row py-1">
                                <div class="col-3">
                                    <strong>{{ ucfirst(__('laravel-crm::lang.issued')) }}</strong>
                                </div>
                                <div class="col">
                                    {{ $invoice->issue_date->format($dateFormat) }}
                                </div>
                            </div>
                            @endif
                            @if($invoice->due_date)
                            <div class="row py-1">
                                <div class="col-3">
                                    <strong>{{ ucfirst(__('laravel-crm::lang.due')) }}</strong>
                                </div>
                                <div class="col">
                                    {{ $invoice->due_date->format($dateFormat) }}
                                    @if(! $invoice->fully_paid_at && $invoice->due_date->diffinDays() > 0 && $invoice->due_date >= \Carbon\Carbon::now()->timezone($timezone))
                                        <small class="text-secondary"> ({{ ucfirst(__('laravel-crm::lang.due_in')) }} {{ $invoice->due_date->diffForHumans(false, true) }})</small>
                                    @elseif(! $invoice->fully_paid_at && $invoice->due_date->diffinDays() <= 0  && $invoice->due_date >= \Carbon\Carbon::now()->timezone($timezone))
                                        <small class="text-secondary"> ({{ ucfirst(__('laravel-crm::lang.due_tomorrow')) }}</small>
                                    @elseif(! $invoice->fully_paid_at && $invoice->due_date < \Carbon\Carbon::now()->timezone($timezone))
                                        <small class="text-danger"> ({{ $invoice->due_date->diffForHumans(false, true) }} {{ __('laravel-crm::lang.overdue') }})</small>
                                    @endif
                                </div>
                            </div>
                            @endif    
                        </div>
                        <div class="col px-5 py-4">
                            <div class="row py-1">
                                <div class="col-3">
                                    <strong>{{ ucfirst(__('laravel-crm::lang.from')) }}</strong>
                                </div>
                                <div class="col">
                                    @if($contactDetails)
                                        {!! nl2br($contactDetails) !!}
                                    @else
                                        {{ $fromName }}
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                    <hr class="mb-5" />
                    <div class="row py-1">
                        <div class="col px-5 py-1">
                            <table class="table table-hover mb-0">
                                <thead>
                                <tr>
                                    <th scope="col">{{ ucfirst(__('laravel-crm::lang.item')) }}</th>
                                    <th scope="col">{{ ucfirst(__('laravel-crm::lang.price')) }}</th>
                                    <th scope="col">{{ ucfirst(__('laravel-crm::lang.quantity')) }}</th>
                                    <th scope="col">{{ $taxName }}</th>
                                    <th scope="col">{{ ucfirst(__('laravel-crm::lang.amount')) }}</th>
                                    <th scope="col">{{ ucfirst(__('laravel-crm::lang.comments')) }}</th>
                                </tr>
                                </thead>
                                <tbody>
                                @foreach($invoice->invoiceLines()->whereNotNull('product_id')->orderBy('order', 'asc')->orderBy('created_at', 'asc')->get() as $invoiceLine)
                                    <tr>
                                        <td>{{ $invoiceLine->product->name ?? null }}</td>
                                        <td>{{ crm_money($invoiceLine->price ?? null, $invoiceLine->currency) }}</td>
                                        <td>{{ $invoiceLine->quantity }}</td>
                                        <td>{{ crm_money($invoiceLine->tax_amount ?? null, $invoiceLine->currency) }}</td>
                                        <td>{{ crm_money($invoiceLine->amount ?? null, $invoiceLine->currency) }}</td>
                                        <td>{{ $invoiceLine->comments }}</td>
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
                                    <td></td>
                                </tr>
                                @if($invoice->discount > 0)
                                <tr>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td><strong>{{ ucfirst(__('laravel-crm::lang.discount')) }}</strong></td>
                                    <td>{{ crm_money($invoice->discount, $invoice->currency) }}</td>
                                    <td></td>
                                </tr>
                                @endif
                                <tr>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td><strong>{{ $taxName }}</strong></td>
                                    <td>{{ crm_money($invoice->tax, $invoice->currency) }}</td>
                                    <td></td>
                                </tr>
                                {{--<tr>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td><strong>{{ ucfirst(__('laravel-crm::lang.adjustment')) }}</strong></td>
                                    <td>{{ crm_money($invoice->adjustments, $invoice->currency) }}</td>
                                     <td></td>
                                </tr>--}}
                                <tr>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td><strong>{{ ucfirst(__('laravel-crm::lang.total')) }}</strong></td>
                                    <td>{{ crm_money($invoice->total, $invoice->currency) }}</td>
                                    <td></td>
                                </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                    <hr class="m-0" />
                    @if($paymentInstructions)
                        <div class="row py-1">
                            <div class="col px-5 py-4">
                                <h5>{{ ucfirst(__('laravel-crm::lang.payment')) }}</h5>
                                {!! nl2br($paymentInstructions) !!}
                            </div>
                        </div>
                    @endif
                    @if($invoice->terms)
                        <div class="row py-1">
                            <div class="col px-5 py-4">
                                <h5>{{ ucfirst(__('laravel-crm::lang.terms')) }}</h5>
                                {!! nl2br($invoice->terms) !!}
                            </div>
                        </div>
                    @endif
                </div>  
            </div>
        </div>
    </main>

@endsection