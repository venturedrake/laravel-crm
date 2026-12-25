<?php

/*
 * LARAVEL_CRM_API_ENABLED=false (config('laravel-crm.api_enabled')) stops the
 * REST API routes from being registered and leaves the web routes alone.
 * Routes are registered at boot, so the config is applied in
 * getEnvironmentSetUp, before the provider boots.
 */

use Illuminate\Support\Facades\Route;

trait BootsWithApiDisabled
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('laravel-crm.api_enabled', false);
    }
}

uses(BootsWithApiDisabled::class);

test('no API routes are registered', function () {
    $api = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'laravel-crm.api.')
            || str_starts_with($route->uri(), 'crm/api/'))
        ->map->uri();

    expect($api->values()->all())->toBe([]);
});

test('the token endpoint returns 404', function () {
    $this->postJson('/crm/api/v2/auth/token', ['email' => 'a@b.c', 'password' => 'secret'])
        ->assertNotFound();
});

test('an entity endpoint returns 404, not 401', function () {
    $this->getJson('/crm/api/v2/leads')->assertNotFound();
});

test('the web, login and public portal routes are still registered', function () {
    expect(Route::has('laravel-crm.leads.index'))->toBeTrue()
        ->and(Route::has('laravel-crm.login'))->toBeTrue();

    $portal = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'p/'));

    expect($portal)->not->toBeEmpty();
});
