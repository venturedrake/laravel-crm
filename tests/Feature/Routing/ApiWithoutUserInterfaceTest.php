<?php

/*
 * The REST API does not depend on config('laravel-crm.user_interface'), so an
 * install can turn off the web interface and keep the API. Routes are
 * registered at boot, so the config is applied in getEnvironmentSetUp.
 */

use Illuminate\Support\Facades\Route;

trait BootsWithoutUserInterface
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('laravel-crm.user_interface', false);
    }
}

uses(BootsWithoutUserInterface::class);

test('the API routes are registered without the user interface', function () {
    expect(Route::has('laravel-crm.api.v2.auth.token.issue'))->toBeTrue()
        ->and(Route::has('laravel-crm.api.v2.leads.index'))->toBeTrue()
        ->and(Route::has('laravel-crm.leads.index'))->toBeFalse();
});

test('the token endpoint still answers', function () {
    $this->postJson('/crm/api/v2/auth/token', [])->assertUnprocessable();
});
