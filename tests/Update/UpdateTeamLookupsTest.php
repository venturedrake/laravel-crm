<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\Support\HostTeams;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeam;

/**
 * A team's lookup rows and pipelines are its own once it has any. Neither
 * laravelcrm:update nor the lookup commands put back what a team changed.
 */
beforeEach(function () {
    $this->enableTeams();
    $this->team = $this->createTeam('Acme');
});

/** The four commands that copy lookup rows to teams, by table. */
const TEAM_LOOKUP_COMMANDS = [
    'labels' => 'laravelcrm:labels',
    'address_types' => 'laravelcrm:addresstypes',
    'contact_types' => 'laravelcrm:contacttypes',
    'organization_types' => 'laravelcrm:organizationtypes',
];

test('renamed, edited and deleted team lookup rows are left alone', function (string $table, string $command) {
    $this->installCrm();

    $rows = DB::table('crm_'.$table)->where('team_id', $this->team)->orderBy('id')->pluck('id');
    expect($rows->count())->toBeGreaterThan(1);

    DB::table('crm_'.$table)->where('id', $rows[0])->update(['name' => 'Renamed', 'description' => 'Edited']);
    DB::table('crm_'.$table)->where('id', $rows[1])->delete();

    $expected = DB::table('crm_'.$table)->where('team_id', $this->team)->orderBy('id')->get()->all();

    // As on a host coming from a release before the team backfill.
    DB::table('crm_settings')->where('name', 'db_update_1201')->update(['value' => 0]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(Artisan::call($command))->toBe(0)
        ->and(DB::table('crm_'.$table)->where('team_id', $this->team)->orderBy('id')->get()->all())->toEqual($expected);
})->with(array_map(fn ($table, $command) => [$table, $command], array_keys(TEAM_LOOKUP_COMMANDS), TEAM_LOOKUP_COMMANDS));

test('the lookup commands seed a team that has no rows', function (string $table, string $command) {
    $this->installCrm();
    $team = $this->createTeam('Globex');

    expect(Artisan::call($command))->toBe(0)
        ->and(DB::table('crm_'.$table)->where('team_id', $team)->pluck('name')->all())
        ->toBe(DB::table('crm_'.$table)->whereNull('team_id')->pluck('name')->all())
        ->not->toBeEmpty();
})->with(array_map(fn ($table, $command) => [$table, $command], array_keys(TEAM_LOOKUP_COMMANDS), TEAM_LOOKUP_COMMANDS));

test('a renamed pipeline stage is left alone', function () {
    $this->installCrm();

    $stages = DB::table('crm_pipeline_stages')->where('team_id', $this->team)->orderBy('id')->pluck('id');
    DB::table('crm_pipeline_stages')->where('id', $stages[0])->update(['name' => 'Our stage']);
    DB::table('crm_pipelines')->where('team_id', $this->team)->limit(1)->update(['name' => 'Our pipeline']);
    DB::table('crm_settings')->where('name', 'db_update_1201')->update(['value' => 0]);

    $pipelines = DB::table('crm_pipelines')->pluck('name', 'id')->all();
    $names = DB::table('crm_pipeline_stages')->pluck('name', 'id')->all();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->pluck('name', 'id')->all())->toBe($pipelines)
        ->and(DB::table('crm_pipeline_stages')->pluck('name', 'id')->all())->toBe($names);
});

test('a host-owned table with the name of a lookup table is not written to', function (string $table, string $command) {
    Schema::create($table, function ($blueprint) {
        $blueprint->id();
        $blueprint->string('external_id')->nullable();
        $blueprint->unsignedBigInteger('team_id')->nullable();
        $blueprint->string('name');
        $blueprint->string('hex')->nullable();
        $blueprint->string('description')->nullable();
        $blueprint->timestamps();
    });
    DB::table($table)->insert(['name' => 'Host row']);

    $this->installCrm();
    Artisan::call($command);

    expect(DB::table($table)->pluck('name')->all())->toBe(['Host row']);
})->with(array_map(fn ($table, $command) => [$table, $command], array_keys(TEAM_LOOKUP_COMMANDS), TEAM_LOOKUP_COMMANDS));

test('the lookup commands do nothing with teams off', function () {
    $this->installCrm();
    $this->createTeam('Globex');
    $before = DB::table('crm_labels')->count();
    config(['laravel-crm.teams' => false]);

    Artisan::call('laravelcrm:labels');

    expect(DB::table('crm_labels')->count())->toBe($before);
});

test('deleted global rows are not copied to teams', function (string $replacement) {
    $this->installCrm();
    $old = ['created_at' => now(), 'updated_at' => now(), 'deleted_at' => now()];
    $new = ['name' => $replacement, 'deleted_at' => null] + $old;

    $stage = DB::table('crm_pipeline_stages')->whereNull('team_id')->orderBy('id')->first();
    DB::table('crm_pipeline_stages')->where('id', $stage->id)->update(['name' => 'Old', 'deleted_at' => now()]);
    DB::table('crm_pipeline_stages')->insert(['external_id' => 'new-stage', 'pipeline_id' => $stage->pipeline_id] + $new);
    DB::table('crm_tax_rates')->insert(['name' => 'Old', 'rate' => 10, 'default' => 1] + $old);
    DB::table('crm_tax_rates')->insert(['rate' => 15, 'default' => 1] + $new);

    foreach (['labels', 'organization_types', 'address_types', 'contact_types', 'industries'] as $table) {
        $key = $table === 'labels' ? ['hex' => '000000'] : [];
        DB::table('crm_'.$table)->insert(['name' => 'Old', 'description' => 'old'] + $key + ($key ? ['external_id' => 'old'] : []) + $old);
        DB::table('crm_'.$table)->insert(['description' => 'new'] + $key + ($key ? ['external_id' => 'new'] : []) + $new);
    }

    $team = $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_tax_rates')->where('team_id', $team)->pluck('rate', 'name')->map(fn ($rate) => (int) $rate)->all())->toBe([$replacement => 15]);

    foreach (['labels', 'organization_types', 'address_types', 'contact_types', 'industries', 'tax_rates', 'pipeline_stages'] as $table) {
        $names = DB::table('crm_'.$table)->where('team_id', $team)->pluck('name');
        $live = DB::table('crm_'.$table)->whereNull('team_id')->whereNull('deleted_at')->pluck('name');

        expect($names->sort()->values()->all())->toBe($live->sort()->values()->all(), $table)
            ->and($names->filter(fn ($name) => $name === $replacement))->toHaveCount(1);
    }
})->with(['a replacement with the same name' => 'Old', 'a replacement with another name' => 'New']);

test('a deleted global pipeline is still copied, because the forms need one', function () {
    $this->installCrm();
    DB::table('crm_pipelines')->whereNull('team_id')->update(['deleted_at' => now()]);
    $team = $this->createTeam('Globex');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(DB::table('crm_pipelines')->where('team_id', $team)->whereNull('deleted_at')->pluck('model')->all())
        ->toBe(DB::table('crm_pipelines')->whereNull('team_id')->pluck('model')->all())
        ->not->toBeEmpty();
});

test("a new team gets the defaults next to rows the host's own hook added", function () {
    $this->installCrm();
    DB::table('crm_tax_rates')->insert(['name' => 'GST', 'rate' => 10, 'default' => 1]);
    DB::table('crm_industries')->insert(['name' => 'Retail']);
    $default = DB::table('crm_address_types')->whereNull('team_id')->orderBy('id')->value('name');

    // The provider looked for the model before teams were on.
    HostTeams::observeCustomModel();

    // Runs before the CRM seeds the team, as a hook in the model's booted() does.
    HostTeam::created(function ($team) use ($default) {
        foreach (['labels', 'organization_types', 'address_types', 'contact_types', 'industries', 'tax_rates'] as $table) {
            DB::table('crm_'.$table)->insert(['team_id' => $team->id, 'name' => 'Host row'] + match ($table) {
                'labels' => ['external_id' => 'host', 'hex' => '000000'],
                'tax_rates' => ['rate' => 5],
                default => [],
            });
        }

        DB::table('crm_address_types')->insert(['team_id' => $team->id, 'name' => $default, 'description' => "The host's"]);
    });

    $team = HostTeam::create(['name' => 'Globex'])->id;
    $names = fn (string $table, ?int $team) => DB::table('crm_'.$table)->where('team_id', $team)->pluck('name')->sort()->values()->all();

    foreach (['labels', 'organization_types', 'address_types', 'contact_types', 'industries', 'tax_rates'] as $table) {
        expect($names($table, null))->not->toBeEmpty()
            ->and($names($table, $team))->toBe(collect($names($table, null))->push('Host row')->sort()->values()->all(), $table);
    }

    expect(DB::table('crm_address_types')->where('team_id', $team)->where('name', $default)->value('description'))->toBe("The host's");

    // From here on the rows are the team's own.
    DB::table('crm_address_types')->where('team_id', $team)->where('name', '!=', 'Host row')->delete();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(Artisan::call('laravelcrm:addresstypes'))->toBe(0)
        ->and($names('address_types', $team))->toBe(['Host row']);
});
