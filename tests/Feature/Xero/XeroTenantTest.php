<?php

use Dcblogdev\Xero\Facades\Xero as XeroFacade;
use Dcblogdev\Xero\Models\XeroToken;
use Dcblogdev\Xero\Xero;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Http\Middleware\Authenticate;
use VentureDrake\LaravelCrm\Http\Middleware\SetApiTeamContext;
use VentureDrake\LaravelCrm\Http\Middleware\TeamsPermission;
use VentureDrake\LaravelCrm\Http\Middleware\XeroTenant;
use VentureDrake\LaravelCrm\Models\Product;

/*
 * With teams on, XeroTenant tells the Xero package which team's account to use.
 * The package falls back to the first token there is, so every request it did
 * not decide for, or decided for before the team was known, used another
 * team's Xero account.
 */
trait BootsWithTeamsAndXero
{
    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // As over HTTP, where the kernel exists before the providers boot.
        $app->make(Kernel::class);

        $app['config']->set('laravel-crm.teams', true);
    }
}

uses(BootsWithTeamsAndXero::class);

beforeEach(function () {
    Schema::create('xero_tokens', function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedBigInteger('team_id')->nullable();
        $table->text('access_token')->nullable();
        $table->string('refresh_token')->nullable();
        $table->string('scopes')->nullable();
        $table->string('tenant_id')->nullable();
        $table->string('tenant_name')->nullable();
        $table->timestamps();
    });

    foreach ([1 => 'First Org', 2 => 'Second Org'] as $team => $name) {
        (new XeroToken)->forceFill(['team_id' => $team, 'tenant_id' => 'tenant-'.$team, 'tenant_name' => $name])->save();
    }

    // The package's own choice of token, without its calls to Xero.
    $this->xero = new class extends Xero
    {
        public array $posts = [];

        public function getTenantName()
        {
            return $this->getTokenData()?->tenant_name;
        }

        public function connect()
        {
            return response('connecting');
        }

        public function disconnect()
        {
            $this->getTokenData()->delete();
        }

        public function __call($function, $args)
        {
            $this->posts[] = [$this->getTenantName(), $function, $args[0]];

            return ['body' => ['Items' => [[
                'ItemID' => 'item-1',
                'Code' => 'W1',
                'Name' => 'Widget',
                'IsTrackedAsInventory' => false,
                'IsSold' => true,
                'IsPurchased' => true,
            ]]]];
        }
    };

    app()->instance('xero', $this->xero);
    Facade::clearResolvedInstance('xero');
});

test('the Xero page shows a user the account of their own team', function () {
    $this->actingAsUserWithPermissions(['edit crm settings'], ['current_team_id' => 2]);

    $this->get(route('laravel-crm.integrations.xero'))->assertOk()
        ->assertSee('Second Org')
        ->assertSee('Disconnect Xero');
});

test('the CRM pages keep the account of the team when the kernel writes the web group again', function () {
    // A provider that boots after the CRM's and changes the kernel's
    // middleware makes it write its own `web` group to the router again,
    // without what the CRM pushed onto it.
    app(Kernel::class)->prependToMiddlewarePriority(Authenticate::class);

    expect(app('router')->getMiddlewareGroups()['web'])->not->toContain(XeroTenant::class);

    $this->actingAsUserWithPermissions(['edit crm settings'], ['current_team_id' => 2]);

    $this->get(route('laravel-crm.integrations.xero'))->assertOk()
        ->assertSee('Second Org')
        ->assertDontSee('First Org');
    $this->get(route('laravel-crm.integrations.xero.disconnect'))->assertRedirect(route('laravel-crm.integrations.xero'));

    expect(XeroToken::pluck('team_id')->all())->toEqual([1]);
});

test('the Xero account is chosen once on a CRM page and after the team on an API route', function () {
    $stack = function (string $name) {
        $route = app('router')->getRoutes()->getByName($name);

        return array_map(fn ($middleware) => explode(':', $middleware)[0], app('router')->gatherRouteMiddleware($route));
    };

    $page = $stack('laravel-crm.integrations.xero');
    $api = $stack('laravel-crm.api.v2.products.store');

    expect(array_keys($page, XeroTenant::class, true))->toHaveCount(1)
        ->and(array_keys($api, XeroTenant::class, true))->toHaveCount(1)
        ->and(array_search(XeroTenant::class, $api, true))->toBeGreaterThan(array_search(SetApiTeamContext::class, $api, true))
        ->and(array_search(XeroTenant::class, $api, true))->toBeGreaterThan(array_search(TeamsPermission::class, $api, true));
});

test('a user with no team neither sees nor disconnects the account of any team', function () {
    $this->actingAsUserWithPermissions(['edit crm settings'], ['current_team_id' => null]);

    $this->get(route('laravel-crm.integrations.xero'))->assertOk()->assertDontSee('First Org');
    $this->get(route('laravel-crm.integrations.xero.disconnect'))->assertRedirect(route('laravel-crm.integrations.xero'));

    expect(XeroToken::count())->toBe(2)
        ->and(XeroFacade::isConnected())->toBeFalse();
});

test('connecting and disconnecting Xero needs the permission to edit settings', function () {
    $this->actingAsUserWithPermissions(['view crm settings'], ['current_team_id' => 1]);

    $this->get(route('laravel-crm.integrations.xero'))->assertOk()->assertDontSee('Disconnect Xero');
    $this->get(route('laravel-crm.integrations.xero.connect'))->assertForbidden();
    $this->get(route('laravel-crm.integrations.xero.disconnect'))->assertForbidden();
    expect(XeroToken::count())->toBe(2);

    $this->actingAsUserWithPermissions(['edit crm settings'], ['current_team_id' => 1]);

    $this->get(route('laravel-crm.integrations.xero.connect'))->assertOk();
    $this->get(route('laravel-crm.integrations.xero.disconnect'))->assertRedirect();
    expect(XeroToken::pluck('team_id')->all())->toEqual([2]);
});

test('the API uses the Xero account of the team named in X-Team-ID', function () {
    $user = $this->actingAsUserWithPermissions(['create crm products'], [
        'current_team_id' => 1,
        'team_ids' => json_encode([1, 2]),
    ]);
    app('auth')->forgetGuards();

    $this->withHeaders([
        'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
        'X-Team-ID' => '2',
    ])->postJson('/crm/api/v2/products', ['name' => 'Widget', 'code' => 'W1', 'unit_price' => 10, 'currency' => 'USD'])
        ->assertCreated();

    expect($this->xero->posts)->toHaveCount(1)
        ->and($this->xero->posts[0][0])->toBe('Second Org')
        ->and(Product::allTeams()->sole()->team_id)->toEqual(2);
});

test('an API update sends a product to the Xero account of its own team', function () {
    $user = $this->actingAsUserWithPermissions(['edit crm products'], [
        'current_team_id' => 1,
        'team_ids' => json_encode([1, 2]),
    ]);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken, 'X-Team-ID' => '2'];
    [$own, $named] = [Product::create(['name' => 'Of team 1', 'team_id' => 1]), Product::create(['name' => 'Of team 2', 'team_id' => 2])];

    // The record of the user's own team is not one of the team in the header.
    app('auth')->forgetGuards();
    $this->withHeaders($headers)->putJson('/crm/api/v2/products/'.$own->external_id, ['name' => 'Renamed'])->assertNotFound();

    expect($this->xero->posts)->toBe([]);

    app('auth')->forgetGuards();
    $this->withHeaders($headers)->putJson('/crm/api/v2/products/'.$named->external_id, ['name' => 'Renamed'])->assertOk();

    expect($this->xero->posts)->toHaveCount(1)
        ->and($this->xero->posts[0][0])->toBe('Second Org');
});
