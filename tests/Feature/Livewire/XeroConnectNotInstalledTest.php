<?php

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Settings\Integrations\Xero\XeroConnect;

/*
 * The Xero settings screen still exists when `dcblogdev/laravel-xero` isn't
 * installed — it has to, because the integrations tab strip and the app layout
 * both build links to `laravel-crm.integrations.xero` by name, so hiding the
 * route would throw a RouteNotFoundException on every page that renders the
 * settings menu. What the screen must not do is offer a "Connect to Xero"
 * button that dead-ends in the connect route, or tell the reader to install a
 * package (issue #189): every CRM user can open it, and none of them can run
 * Composer from there.
 *
 * The suite installs the package as a dev dependency, so `$installed` is true
 * here and the absent branch is reached by setting the property directly.
 */

beforeEach(function () {
    $this->actingAsUserWithPermissions([
        'view crm settings',
        'edit crm settings',
    ]);
});

it('says Xero is unavailable, without install instructions or a dead connect button', function () {
    Livewire::test(XeroConnect::class)
        ->set('installed', false)
        ->assertSee("The Xero integration isn't available in this CRM.")
        ->assertSee('ask the person who manages your CRM installation')
        ->assertDontSee('composer')
        ->assertDontSee('dcblogdev')
        ->assertDontSee('Guzzle')
        ->assertDontSee('Connect to Xero');
});

it('shows the same message to a user who cannot edit the settings', function () {
    $this->actingAsUserWithPermissions(['view crm settings']);

    Livewire::test(XeroConnect::class)
        ->set('installed', false)
        ->assertSee("The Xero integration isn't available in this CRM.")
        ->assertDontSee('composer')
        ->assertDontSee('dcblogdev')
        ->assertDontSee('Guzzle')
        ->assertDontSee('Connect to Xero');
});

it('offers the connect button once the package is installed', function () {
    Livewire::test(XeroConnect::class)
        ->set('installed', true)
        ->assertSee('Connect to Xero')
        ->assertDontSee("The Xero integration isn't available");
});
