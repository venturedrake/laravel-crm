<?php

use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Livewire\Portal\Features\PublicFeatureBoard;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Feature;
use VentureDrake\LaravelCrm\Models\FeatureStatus;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

/**
 * With teams on, a signed-in user whose team was deleted, or who was removed
 * from it, has no current team. BelongsToTeamsScope then added no condition at
 * all, so the dashboard, which needs no permission, showed every tenant's data.
 */
function userWithoutTeam(array $attributes = []): User
{
    return User::create($attributes + [
        'name' => 'Teamless',
        'email' => 'teamless-'.uniqid().'@example.com',
        'password' => bcrypt('secret-password'),
        'crm_access' => 1,
    ]);
}

beforeEach(function () {
    config()->set('laravel-crm.teams', true);

    foreach ([1, 2, null] as $team) {
        Lead::create(['title' => 'Lead of '.($team ?? 'nobody'), 'team_id' => $team]);
        Deal::create(['title' => 'Deal of '.($team ?? 'nobody'), 'team_id' => $team, 'amount' => 1111]);
        Task::create(['name' => 'Task of '.($team ?? 'nobody'), 'team_id' => $team, 'due_at' => now()->addWeek()]);
    }
});

afterEach(function () {
    config()->set('laravel-crm.teams', false);
});

test('a CRM user with no team sees no records', function () {
    $this->actingAs(userWithoutTeam());

    expect(Lead::count())->toBe(0)
        ->and(Lead::withTrashed()->count())->toBe(0)
        ->and(Lead::query()->allTeams()->count())->toBe(3);
});

test('the CRM owner with no team sees no records either', function () {
    config()->set('laravel-crm.crm_owner', 'boss@example.com');
    $this->actingAs(userWithoutTeam(['email' => 'boss@example.com', 'crm_access' => 0]));

    expect(Lead::count())->toBe(0);
});

test('the dashboard shows a user with no team nothing of any team', function () {
    $this->actingAs(userWithoutTeam());

    $this->get('/crm/dashboard')->assertOk()->assertDontSee('Task of');

    $dashboard = Livewire::test(Dashboard::class)->assertDontSee('Task of');

    expect($dashboard->instance()->openDealsCount)->toBe(0)
        ->and($dashboard->instance()->openDealsValue)->toBe(0);
});

test('the API shows a token whose user has no team only the team it names', function () {
    $user = userWithoutTeam(['team_ids' => json_encode([1])]);
    $headers = ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    [$own, $other] = [Lead::firstWhere('team_id', 1), Lead::firstWhere('team_id', 2)];

    $this->withHeaders($headers)->getJson('/crm/api/v2/leads')->assertOk()->assertJsonPath('meta.total', 0);
    $this->withHeaders($headers)->getJson('/crm/api/v2/leads/'.$own->external_id)->assertNotFound();

    app('auth')->forgetGuards();
    $headers['X-Team-ID'] = '1';

    $this->withHeaders($headers)->getJson('/crm/api/v2/leads')->assertOk()->assertJsonPath('meta.total', 1);
    app('auth')->forgetGuards();
    $this->withHeaders($headers)->getJson('/crm/api/v2/leads/'.$own->external_id)->assertOk();
    app('auth')->forgetGuards();
    $this->withHeaders($headers)->getJson('/crm/api/v2/leads/'.$other->external_id)->assertNotFound();
});

test('a team the user is not in cannot be named to see its records', function () {
    $this->actingAs(userWithoutTeam(['team_ids' => json_encode([1])]));
    request()->headers->set('X-Team-ID', '2');

    expect(Lead::count())->toBe(0);
});

test('a user with no CRM access, a guest and the console are not affected', function () {
    expect(Lead::count())->toBe(3);

    $this->actingAs(userWithoutTeam(['crm_access' => 0]));

    expect(Lead::count())->toBe(3);
});

test('a user with a team, or with teams off, is not affected', function () {
    $this->actingAs($user = userWithoutTeam(['current_team_id' => 2]));

    expect(Lead::pluck('title')->all())->toBe(['Lead of 2']);

    config()->set('laravel-crm.teams', false);
    $user->forceFill(['current_team_id' => null])->save();

    expect(Lead::count())->toBe(3);
});

test('a user with no team reads the settings of the install, not of a team', function () {
    Setting::query()->delete();
    Setting::create(['name' => 'organization_name', 'value' => 'A Co', 'team_id' => 1]);
    Setting::create(['name' => 'currency', 'value' => 'NZD']);
    $service = app('laravel-crm.settings');
    $service->forgetCache();

    // A guest fills the shared key first, with every team's rows.
    expect($service->get('organization_name'))->toBe('A Co');

    $this->actingAs(userWithoutTeam());

    expect($service->get('organization_name'))->toBeNull()
        ->and($service->get('currency'))->toBe('NZD');
});

test('the CRM pages of a user with no team insert no settings, so the console keeps its timezone', function () {
    Setting::query()->delete();
    Setting::create(['name' => 'timezone', 'value' => 'Australia/Sydney', 'team_id' => 1]);
    cache()->flush();

    $this->actingAs(userWithoutTeam());
    $this->get('/crm/dashboard')->assertOk();

    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    expect(app('laravel-crm.settings')->get('timezone'))->toBe('Australia/Sydney')
        ->and(Setting::withoutGlobalScopes()->whereNull('team_id')->count())->toBe(0);
});

test('a record of a user with no team does not start the numbers of the next team again', function () {
    $last = Lead::query()->allTeams()->max('number');
    cache()->flush();

    $this->actingAs(userWithoutTeam());
    expect(Lead::create(['title' => 'Mine'])->number)->toBe($last + 1);

    $this->actingAs(userWithoutTeam(['current_team_id' => 1]));
    expect(Lead::create(['title' => 'Theirs'])->number)->toBe($last + 2);
});

/** Post the dashboard's own request to change the period, as the browser does. */
function updateDashboardFromSnapshot($test, string $snapshot)
{
    // Each request is a new process. Here Livewire would remember the last one,
    // and not check the same page again.
    Livewire::flushState();

    return $test->withHeaders(['X-Livewire' => '1'])->postJson(
        app(HandleRequests::class)->getUpdateUri(),
        ['components' => [['snapshot' => $snapshot, 'updates' => ['period' => 'all_time'], 'calls' => []]]],
    );
}

test('a saved dashboard request answers only someone who can open the dashboard', function () {
    $this->actingAs($user = userWithoutTeam(['current_team_id' => 1]));
    preg_match_all('/wire:snapshot="([^"]+)"/', $this->get('/crm/dashboard')->assertOk()->getContent(), $matches);
    $snapshot = collect($matches[1])
        ->map(fn (string $value) => html_entity_decode($value, ENT_QUOTES))
        ->firstOrFail(fn (string $value) => str_contains($value, 'revenueChart'));

    $response = updateDashboardFromSnapshot($this, $snapshot)->assertOk();
    expect($response->getContent())->toContain('Task of 1')->not->toContain('Task of 2');

    // Removed from the team, with the tab still open.
    $user->forceFill(['current_team_id' => null])->save();
    expect(updateDashboardFromSnapshot($this, $snapshot)->assertOk()->getContent())->not->toContain('Task of');

    // From the CRM as well.
    $user->forceFill(['crm_access' => 0])->save();
    updateDashboardFromSnapshot($this, $snapshot)->assertForbidden();

    // Signed out.
    app('auth')->forgetGuards();
    $this->flushSession();
    updateDashboardFromSnapshot($this, $snapshot)->assertUnauthorized();
});

test('a CRM user with no team can use the public feature board like any visitor', function () {
    config()->set('laravel-crm.modules', ['features']);
    $status = FeatureStatus::create(['name' => 'Planned', 'order' => 1, 'team_id' => 1, 'is_default' => true]);
    $feature = Feature::create(['title' => 'Idea', 'is_public' => true, 'team_id' => 1, 'feature_status_id' => $status->id]);
    $url = '/p/features/'.$feature->external_id;

    $this->actingAs(userWithoutTeam());

    $this->get($url)->assertOk()->assertSee('Idea')->assertSee('Planned');
    $this->post($url.'/vote')->assertRedirect();
    $this->post($url.'/comments', ['body' => 'Yes please'])->assertRedirect();
    $this->followingRedirects()->post('/p/features/submit', ['title' => 'Another idea'])->assertOk()->assertSee('Another idea');

    // An update of the board is not on a portal route.
    $board = Livewire::test(PublicFeatureBoard::class, ['portalTeamId' => 1])->set('sort', 'newest');
    expect($board->viewData('features')->firstWhere('id', $feature->id)->status?->name)->toBe('Planned');
});
