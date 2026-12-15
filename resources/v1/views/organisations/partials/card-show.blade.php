@component('laravel-crm::components.card')

    @component('laravel-crm::components.card-header')

        @slot('title')
            {{ $organization->name }} <small>@include('laravel-crm::partials.labels',[
                            'labels' => $organization->labels
                    ])</small>
        @endslot

        @slot('actions')
            <span class="float-right">
                @include('laravel-crm::partials.return-button',[
                    'model' => $organization,
                    'route' => 'organizations'
                ]) | 
                @hasleadsenabled
                @can('create crm leads')
                    <a href="{{ route('laravel-crm.leads.create', ['model' => 'organization', 'id' => $organization->id]) }}" class="btn btn-outline-secondary btn-sm"><span class="fa fa-arrow-right" aria-hidden="true"></span> <span class="fa fa-crosshairs" aria-hidden="true"></span></a>
                @endcan
                @endhasleadsenabled
                @hasdealsenabled
                @can('create crm deals')
                    <a href="{{ route('laravel-crm.deals.create', ['model' => 'organization', 'id' => $organization->id]) }}" class="btn btn-outline-secondary btn-sm"><span class="fa fa-arrow-right" aria-hidden="true"></span> <span class="fa fa-dollar" aria-hidden="true"></span></a>
                @endcan
                @endhasdealsenabled
                @hasquotesenabled
                @can('create crm quotes')
                    <a href="{{ route('laravel-crm.quotes.create', ['model' => 'organization', 'id' => $organization->id]) }}" class="btn btn-outline-secondary btn-sm"><span class="fa fa-arrow-right" aria-hidden="true"></span> <span class="fa fa-file-text" aria-hidden="true"></span></a>
                @endcan
                @endhasquotesenabled
                @hasordersenabled
                @can('create crm orders')
                    <a href="{{ route('laravel-crm.orders.create', ['model' => 'organization', 'id' => $organization->id]) }}" class="btn btn-outline-secondary btn-sm"><span class="fa fa-arrow-right" aria-hidden="true"></span> <span class="fa fa-shopping-cart" aria-hidden="true"></span></a>
                @endcan
                @endhasordersenabled
                @include('laravel-crm::partials.navs.activities') | 
                @can('edit crm organizations')
                <a href="{{ url(route('laravel-crm.organizations.edit', $organization)) }}" type="button" class="btn btn-outline-secondary btn-sm"><span class="fa fa-edit" aria-hidden="true"></span></a>
                @endcan
                @can('delete crm organizations')
                <form action="{{ route('laravel-crm.organizations.destroy',$organization) }}" method="POST" class="form-check-inline mr-0 form-delete-button">
                    {{ method_field('DELETE') }}
                    {{ csrf_field() }}
                    <button class="btn btn-danger btn-sm" type="submit" data-model="{{ __('laravel-crm::lang.organization') }}"><span class="fa fa-trash-o" aria-hidden="true"></span></button>
                </form>
                @endcan    
            </span>
        @endslot

    @endcomponent

    @component('laravel-crm::components.card-body')

        <div class="row">
            <div class="col-sm-6 border-right">
                <h6 class="text-uppercase">{{ ucfirst(__('laravel-crm::lang.details')) }}</h6>
                <hr />
                <dl class="row">
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.name')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->name }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.type')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->organizationType->name ?? null }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.vat_number')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->vat_number }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.industry')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->industry->name ?? null }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.timezone')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->timezone->name ?? null }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.number_of_employees')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->number_of_employees }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.annual_revenue')) }}</dt>
                    <dd class="col-sm-9">{{ crm_money($organization->annual_revenue, \VentureDrake\LaravelCrm\Support\Money::crmCurrency()) }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.linkedin')) }}</dt>
                    <dd class="col-sm-9">https://linkedin.com/company/{{ $organization->linkedin }}</dd>
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.description')) }}</dt>
                    <dd class="col-sm-9">{{ $organization->description }}</dd>
                    @foreach($phones as $phone)
                        <dt class="col-sm-3 text-right">{{ ucfirst($phone->type) }} {{ ucfirst(__('laravel-crm::lang.phone')) }}</dt>
                        <dd class="col-sm-9">
                            <a href="tel:{{ $phone->number }}">{{ $phone->number }}</a> {{ ($phone->primary) ? '(Primary)' : null }}
                        </dd>
                    @endforeach
                    @foreach($emails as $email)
                        <dt class="col-sm-3 text-right">{{ ucfirst($email->type) }} {{ ucfirst(__('laravel-crm::lang.email')) }}</dt>
                        <dd class="col-sm-9">
                            <a href="mailto:{{ $email->address }}">{{ $email->address }}</a> {{ ($email->primary) ? '(Primary)' : null }}
                        </dd>
                    @endforeach
                    @foreach($addresses as $address)
                        <dt class="col-sm-3 text-right">{{ ($address->addressType) ? ucfirst($address->addressType->name).' ' : null }}{{ ucfirst(__('laravel-crm::lang.address')) }}</dt>
                        <dd class="col-sm-9">
                            {{ \VentureDrake\LaravelCrm\Http\Helpers\AddressLine\addressSingleLine($address) }} {{ ($address->primary) ? '(Primary)' : null }}
                        </dd>
                    @endforeach
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.integrations')) }}</dt>
                    <dd class="col-sm-9">@if($organization->xeroContact)<img src="/vendor/laravel-crm/img/xero-icon.png" height="20" />@endif</dd>
                </dl>
                <h6 class="text-uppercase mt-4">{{ ucfirst(__('laravel-crm::lang.owner')) }}</h6>
                <hr />
                <dl class="row">
                    <dt class="col-sm-3 text-right">{{ ucfirst(__('laravel-crm::lang.name')) }}</dt>
                    <dd class="col-sm-9">
                        @if($organization->ownerUser)<a href="{{ route('laravel-crm.users.show', $organization->ownerUser) }}">{{ $organization->ownerUser->name ?? null }}</a> @else  {{ ucfirst(__('laravel-crm::lang.unallocated')) }} @endif
                    </dd>
                </dl>
                @livewire('related-contact-people',[
                    'model' => $organization
                ])
                @livewire('related-contact-organizations',[
                    'model' => $organization
                ])
                @can('view crm deals')
                    <h6 class="text-uppercase mt-4 section-h6-title"><span>{{ ucfirst(__('laravel-crm::lang.deals')) }} ({{ $organization->deals->count() }})</span>@can('create crm deals')<span class="float-right"><a href="{{ url(route('laravel-crm.deals.create',['model' => 'organization', 'id' => $organization->id])) }}" class="btn btn-outline-secondary btn-sm"><span class="fa fa-plus" aria-hidden="true"></span></a></span>@endcan</h6>
                    <hr />
                    @foreach($organization->deals as $deal)
                        <p>{{ $deal->title }}<br />
                            <small>{{ crm_money($deal->amount, $deal->currency) }}</small></p>
                    @endforeach
                @endcan
            </div>
            <div class="col-sm-6">
                @include('laravel-crm::partials.activities', [
                    'model' => $organization
                ])
            </div>
        </div>

    @endcomponent

@endcomponent    