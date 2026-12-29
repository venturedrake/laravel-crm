<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use VentureDrake\LaravelCrm\Http\Middleware\RouteSubdomain;
use VentureDrake\LaravelCrm\Http\Middleware\SetApiTeamContext;
use VentureDrake\LaravelCrm\Http\Middleware\TeamsPermission;
use VentureDrake\LaravelCrm\Http\Middleware\XeroTenant;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Models\Label;

/*
 * Changing the middleware priority for a CRM domain makes the kernel write its
 * own groups to the router again, which dropped everything pushed onto `web`
 * before it, so with teams on neither the team's roles nor its Xero account
 * were selected.
 */
trait BootsWithRouteDomainAndTeams
{
    protected function getPackageProviders($app)
    {
        $providers = parent::getPackageProviders($app);
        array_splice($providers, array_search(LaravelCrmServiceProvider::class, $providers), 0, [PushesToWebGroup::class]);

        return $providers;
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // As over HTTP, where the kernel exists before the providers boot.
        $app->make(Kernel::class);

        $app['config']->set('laravel-crm.teams', true);
        $app['config']->set('laravel-crm.route_domain', 'crm.example.com.au');
        $app['config']->set('laravel-crm.route_prefix', '');
    }
}

class PushesToWebGroup extends ServiceProvider
{
    public function boot()
    {
        $this->app['router']->pushMiddlewareToGroup('web', AnotherPackagesMiddleware::class);
        $this->app['router']->aliasMiddleware('verified', AnotherPackagesMiddleware::class);
        array_unshift($this->app['router']->middlewarePriority, AnotherPackagesMiddleware::class);
    }
}

class AnotherPackagesMiddleware
{
    public function handle($request, Closure $next)
    {
        return $next($request);
    }
}

uses(BootsWithRouteDomainAndTeams::class);

test('a CRM domain keeps what was pushed onto the web group', function () {
    expect(app('router')->getMiddlewareGroups()['web'])
        ->toContain(TeamsPermission::class, XeroTenant::class, AnotherPackagesMiddleware::class);
});

test('the priority change keeps what another package changed on the router', function () {
    expect(app('router')->getMiddleware()['verified'])->toBe(AnotherPackagesMiddleware::class)
        ->and(app('router')->middlewarePriority)
        ->toContain(AnotherPackagesMiddleware::class, RouteSubdomain::class, SetApiTeamContext::class);
});

test('a saved request from a CRM page is not answered on another host', function () {
    config()->set('laravel-crm.teams', false);
    Label::create(['name' => 'Secret label', 'hex' => 'ff0000']);
    $this->actingAsUserWithPermissions(['view crm labels']);

    preg_match_all('/wire:snapshot="([^"]+)"/', $this->get('http://crm.example.com.au/labels')->assertOk()->getContent(), $matches);
    $snapshot = collect($matches[1])
        ->map(fn (string $value) => html_entity_decode($value, ENT_QUOTES))
        ->firstOrFail(fn (string $value) => str_contains($value, 'label-index'));
    $path = parse_url(app(HandleRequests::class)->getUpdateUri(), PHP_URL_PATH);
    $update = function (string $host) use ($path, $snapshot) {
        Livewire::flushState();

        return $this->withHeaders(['X-Livewire' => '1'])->postJson('http://'.$host.$path, [
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]]]],
        ]);
    };

    expect($update('crm.example.com.au')->assertOk()->getContent())->toContain('Secret label');

    app('auth')->forgetGuards();
    $this->flushSession();

    $update('crm.example.com.au')->assertUnauthorized();
    $update('www.example.com.au')->assertNotFound();
});
