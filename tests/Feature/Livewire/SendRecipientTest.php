<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceRelatedIndex;
use VentureDrake\LaravelCrm\Livewire\Invoices\InvoiceSend;
use VentureDrake\LaravelCrm\Livewire\PurchaseOrders\PurchaseOrderRelatedIndex;
use VentureDrake\LaravelCrm\Livewire\PurchaseOrders\PurchaseOrderSend;
use VentureDrake\LaravelCrm\Livewire\Quotes\QuoteSend;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

/*
 * Issue #187: To was blank when the contact's only email was not marked
 * primary. That address is now filled in. With several and none marked, To
 * stays blank, because the CRM cannot know which one is meant, and the drawer
 * lists them to click.
 */

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);

    Setting::query()->delete();
    app('laravel-crm.settings')->set('organization_name', 'Acme Pty Ltd');
    app('laravel-crm.settings')->forgetCache();
});

dataset('recipient drawers', [
    'quote' => [QuoteSend::class, 'quote', fn (array $attributes) => Quote::create(['title' => 'Q', 'currency' => 'USD', 'total' => 110] + $attributes)],
    'invoice' => [InvoiceSend::class, 'invoice', fn (array $attributes) => Invoice::create(['currency' => 'USD', 'total' => 110] + $attributes)],
    'purchase order' => [PurchaseOrderSend::class, 'purchaseOrder', fn (array $attributes) => PurchaseOrder::create(['currency' => 'USD', 'total' => 110] + $attributes)],
]);

/**
 * The drawer, opened. The purchase order one has no open(): it fills in mount().
 */
function openRecipientDrawer(string $component, string $parameter, $record)
{
    $drawer = Livewire::test($component, [$parameter => $record]);

    return method_exists($component, 'open') ? $drawer->call('open') : $drawer;
}

it('fills in or offers the contact\'s addresses', function (string $component, string $parameter, Closure $record, array $emails, ?string $to, array $suggestions) {
    $person = Person::create(['first_name' => 'Jane']);

    foreach ($emails as [$address, $primary]) {
        $person->emails()->create(['address' => $address, 'primary' => $primary]);
    }

    $drawer = openRecipientDrawer($component, $parameter, $record(['person_id' => $person->id]))
        ->assertSet('to', $to);

    expect($drawer->instance()->recipientSuggestions)->toBe($suggestions);

    $hint = ucfirst(__('laravel-crm::lang.no_primary_email_choose'));
    $suggestions ? $drawer->assertSee($hint) : $drawer->assertDontSee($hint);

    foreach ($suggestions as $address) {
        $drawer->assertSeeHtml('x-on:click="$wire.to = \''.$address.'\'">'.$address.'</button>');
    }
})->with('recipient drawers')->with([
    'no email' => [[], null, []],
    'one unmarked' => [[['a@example.com', 0]], 'a@example.com', []],
    'one marked' => [[['a@example.com', 1]], 'a@example.com', []],
    'several, one marked' => [[['a@example.com', 0], ['b@example.com', 1]], 'b@example.com', []],
    'several, none marked' => [[['a@example.com', 0], ['b@example.com', 0]], null, ['a@example.com', 'b@example.com']],
    'the same address twice' => [[['a@example.com', 0], ['b@example.com', 0], ['a@example.com', 0]], null, ['a@example.com', 'b@example.com']],
    'one and a blank row' => [[['a@example.com', 0], ['', 0]], 'a@example.com', []],
    'several and a blank row' => [[['a@example.com', 0], ['', 0], ['b@example.com', 0]], null, ['a@example.com', 'b@example.com']],
]);

it('offers nothing for a document with no contact', function (string $component, string $parameter, Closure $record) {
    $drawer = openRecipientDrawer($component, $parameter, $record([]))->assertSet('to', null);

    expect($drawer->instance()->recipientSuggestions)->toBe([]);
})->with('recipient drawers');

it('renders a shared drawer before it has a document', function (string $component) {
    Livewire::test($component)->assertOk()->assertSet('to', null);
})->with(['quote' => [QuoteSend::class], 'invoice' => [InvoiceSend::class]]);

it('offers the addresses of the document a shared drawer is opened for', function () {
    $several = Person::create(['first_name' => 'Jane']);
    $several->emails()->create(['address' => 'a@example.com', 'primary' => 0]);
    $several->emails()->create(['address' => 'b@example.com', 'primary' => 0]);
    $single = Person::create(['first_name' => 'Joe']);
    $single->emails()->create(['address' => 'joe@example.com', 'primary' => 0]);

    $first = Invoice::create(['currency' => 'USD', 'total' => 110, 'person_id' => $several->id]);
    $second = Invoice::create(['currency' => 'USD', 'total' => 110, 'person_id' => $single->id]);

    Livewire::test(InvoiceSend::class)
        ->dispatch('invoice-send', id: $first->id)
        ->assertSet('to', null)
        ->assertSee('b@example.com')
        ->dispatch('invoice-send', id: $second->id)
        ->assertSet('to', 'joe@example.com')
        ->assertDontSee('b@example.com');
});

it('escapes an address in the markup and in the script', function () {
    $address = "x'\"></button><script>alert(1)</script>@example.com";

    $person = Person::create(['first_name' => 'Jane']);
    $person->emails()->create(['address' => $address, 'primary' => 0]);
    $person->emails()->create(['address' => 'b@example.com', 'primary' => 0]);

    $html = openRecipientDrawer(InvoiceSend::class, 'invoice', Invoice::create(['currency' => 'USD', 'total' => 110, 'person_id' => $person->id]))->html();

    expect($html)->not->toContain('<script>alert(1)')
        ->toContain('$wire.to = \'x\u0027\u0022\u003E')
        ->toContain('>'.e($address).'</button>');
});

it('does not query the emails once per row of an order\'s documents', function (string $component, string $model) {
    $order = Order::create(['currency' => 'USD', 'total' => 110]);

    foreach (range(1, 4) as $i) {
        $person = Person::create(['first_name' => 'Jane']);
        $person->emails()->create(['address' => "a{$i}@example.com", 'primary' => 0]);
        $person->emails()->create(['address' => "b{$i}@example.com", 'primary' => 0]);
        $model::create(['currency' => 'USD', 'total' => 110, 'order_id' => $order->id, 'person_id' => $person->id]);
    }

    DB::enableQueryLog();
    Livewire::test($component, ['model' => $order])->assertSee('a1@example.com')->assertSee('b4@example.com');
    $queries = array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'from "crm_emails"'));
    DB::disableQueryLog();

    // One for the primary emails and one for all of them.
    expect($queries)->toHaveCount(2);
})->with([
    'invoices' => [InvoiceRelatedIndex::class, Invoice::class],
    'purchase orders' => [PurchaseOrderRelatedIndex::class, PurchaseOrder::class],
]);
