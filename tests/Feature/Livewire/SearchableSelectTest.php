<?php

/*
 * Issue #172: country and currency are searchable selects. The list itself is
 * built in the browser (tests/browser/searchable-select.spec.js); here the real
 * blades are rendered to check what each select is bound to, and that the
 * values still save.
 */

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Deals\DealCreate;
use VentureDrake\LaravelCrm\Livewire\Deliveries\DeliveryCreate;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceCreate;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadCreate;
use VentureDrake\LaravelCrm\Livewire\Orders\OrderCreate;
use VentureDrake\LaravelCrm\Livewire\Orders\OrderEdit;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationCreate;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationEdit;
use VentureDrake\LaravelCrm\Livewire\Products\ProductCreate;
use VentureDrake\LaravelCrm\Livewire\PurchaseOrders\PurchaseOrderCreate;
use VentureDrake\LaravelCrm\Livewire\Quotes\QuoteCreate;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

class SearchableSelectValidation extends Component
{
    public ?string $country = null;

    public function save()
    {
        $this->validate(['country' => 'required']);
    }

    public function render()
    {
        return <<<'BLADE'
            <div><x-crm-searchable-select wire:model="country" label="Country" :options="[]" required /></div>
            BLADE;
    }
}

/**
 * The properties the searchable selects in the markup are bound to, by the end
 * of their id, in page order.
 */
function searchableSelects(string $html): array
{
    preg_match_all('/<input[^>]*?\sid="crm-select-[^"]*?-((?:addresses-\w+-|address_)?(?:country|currency))"/s', $html, $matches);

    return $matches[1];
}

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'country'], ['value' => 'Australia']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);
    app('laravel-crm.settings')->forgetCache();

    foreach ([Lead::class, Deal::class, Quote::class, Order::class, Invoice::class, PurchaseOrder::class, Delivery::class] as $model) {
        Pipeline::create(['external_id' => Str::uuid()->toString(), 'name' => class_basename($model), 'model' => $model])
            ->pipelineStages()->create(['external_id' => Str::uuid()->toString(), 'name' => 'Draft', 'order' => 0]);
    }

    AddressType::firstOrCreate(['name' => 'Billing']);
    AddressType::firstOrCreate(['name' => 'Shipping']);
});

test('the forms render a searchable select for each country and currency', function (string $component, array $selects) {
    $html = Livewire::test($component)->assertOk()->html();

    expect(searchableSelects($html))->toContain(...$selects)
        // No plain country or currency select is left.
        ->and($html)->not->toMatch('/<select[^>]*wire:model[^>]*(country|currency)"/');
})->with([
    'lead' => [LeadCreate::class, ['address_country', 'currency']],
    'deal' => [DealCreate::class, ['address_country', 'currency']],
    'quote' => [QuoteCreate::class, ['currency']],
    'order' => [OrderCreate::class, ['currency', 'addresses-billing-country', 'addresses-shipping-country']],
    'invoice' => [InvoiceCreate::class, ['currency']],
    'purchase order' => [PurchaseOrderCreate::class, ['currency']],
    'delivery' => [DeliveryCreate::class, ['addresses-shipping-country']],
    'product' => [ProductCreate::class, ['currency']],
    'organization' => [OrganizationCreate::class, ['addresses-0-country']],
]);

test('no view uses a plain select for countries or currencies', function () {
    $plain = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(realpath(__DIR__.'/../../../resources/views'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match('/<x-mary-select[^>]*:options="[^"]*(countries|currencies|currencyOptions)/', file_get_contents($file->getPathname()))) {
            $plain[] = $file->getFilename();
        }
    }

    expect($plain)->toBe([]);
});

test('the options are sent once, not as markup', function () {
    // The product form holds its currency list in no public property, so the
    // only copy in the HTML is the select's own.
    $html = Livewire::test(ProductCreate::class)->html();

    expect(substr_count($html, 'Swiss Franc (CHF)'))->toBe(1);
});

test('a live select stays live and a deferred one deferred', function () {
    expect(Livewire::test(InvoiceCreate::class)->html())->toContain("entangle('currency').live")
        ->and(Livewire::test(LeadCreate::class)->html())->toContain("entangle('currency')")
        ->not->toContain("entangle('currency').live");
});

test('a validation error is shown on the select', function () {
    Livewire::test(SearchableSelectValidation::class)
        ->assertDontSeeHtml('!select-error')
        ->call('save')
        ->assertHasErrors('country')
        ->assertSeeHtml('!select-error')
        ->assertSee('The country field is required.');
});

test('an order keeps its saved country and currency on edit and saves changed ones', function () {
    $order = Order::create(['currency' => 'CHF', 'organization_id' => Organization::create(['name' => 'Alpine AG'])->id]);
    $order->addresses()->create([
        'external_id' => Str::uuid()->toString(), 'line1' => 'Bahnhofstrasse 1', 'country' => 'Switzerland',
        'address_type_id' => AddressType::where('name', 'Shipping')->value('id'),
    ]);

    $component = Livewire::test(OrderEdit::class, ['order' => $order])
        ->assertSet('currency', 'CHF')
        ->assertSet('addresses.shipping.country', 'Switzerland');

    $component->set('currency', 'SEK')
        ->set('addresses.shipping.country', 'Sweden')
        ->call('save')
        ->assertHasNoErrors();

    expect($order->fresh()->currency)->toBe('SEK')
        ->and($order->addresses()->pluck('country')->all())->toBe(['Sweden']);
});

test('after an address row is deleted the other keeps its own select and country', function () {
    $organization = Organization::create(['name' => 'Two addresses']);
    foreach (['First street' => 'Australia', 'Second street' => 'Sweden'] as $line1 => $country) {
        $organization->addresses()->create(['external_id' => Str::uuid()->toString(), 'line1' => $line1, 'country' => $country]);
    }

    $component = Livewire::test(OrganizationEdit::class, ['organization' => $organization])
        ->call('deleteAddress', 0);

    expect(searchableSelects($component->html()))->toBe(['addresses-1-country']);

    $component->set('addresses.1.country', 'Switzerland')->call('save')->assertHasNoErrors();

    expect($organization->addresses()->get()->map->only(['line1', 'country'])->all())
        ->toBe([['line1' => 'Second street', 'country' => 'Switzerland']]);
});
