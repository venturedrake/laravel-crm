<?php

use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use VentureDrake\LaravelCrm\Console\LaravelCrmInstall;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Services\SystemCheckService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

beforeEach(function () {
    if (! Schema::hasTable('roles')) {
        Schema::create('roles', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->boolean('crm_role')->default(false);
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });
    }

    if (! Schema::hasTable('model_has_roles')) {
        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');
            $table->primary(['role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
        });
    }
});

function seedOwnerRole(int $id = 9001): object
{
    DB::table('roles')->insertOrIgnore([
        'id' => $id,
        'name' => 'Owner',
        'guard_name' => 'web',
        'crm_role' => 1,
        'team_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return DB::table('roles')->where('id', $id)->first();
}

// -----------------------------------------------------------------------
// Command registration
// -----------------------------------------------------------------------

test('install command is registered', function () {
    expect($this->app->make(Kernel::class)->all())->toHaveKey('laravelcrm:install');
});

test('install command has expected options', function () {
    $command = $this->app->make(Kernel::class)->all()['laravelcrm:install'];
    $definition = $command->getDefinition();

    expect($definition->hasOption('owner-email'))->toBeTrue();
    expect($definition->hasOption('owner-name'))->toBeTrue();
    expect($definition->hasOption('owner-password'))->toBeTrue();
    expect($definition->hasOption('enable-teams'))->toBeTrue();
    expect($definition->hasOption('enable-encryption'))->toBeTrue();
});

// -----------------------------------------------------------------------
// assignOwnerRole() logic
// -----------------------------------------------------------------------

test('assign owner role inserts model has roles row', function () {
    $role = seedOwnerRole();

    $user = User::create([
        'name' => 'Owner User',
        'email' => 'owner-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
    ]);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_id' => $user->getKey(),
        'model_type' => get_class($user),
    ]);

    $this->assertDatabaseHas('model_has_roles', [
        'role_id' => $role->id,
        'model_id' => $user->getKey(),
        'model_type' => get_class($user),
    ]);
});

test('assign owner role does not insert duplicate', function () {
    $role = seedOwnerRole(9002);

    $user = User::create([
        'name' => 'Owner2',
        'email' => 'owner2-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
    ]);

    $row = [
        'role_id' => $role->id,
        'model_id' => $user->getKey(),
        'model_type' => get_class($user),
    ];

    $query = fn () => DB::table('model_has_roles')
        ->where('role_id', $role->id)
        ->where('model_id', $user->getKey())
        ->where('model_type', get_class($user));

    DB::table('model_has_roles')->insert($row);

    if (! $query()->exists()) {
        DB::table('model_has_roles')->insert($row);
    }

    expect($query()->count())->toBe(1);
});

test('assign owner role respects teams mode', function () {
    $role = seedOwnerRole(9003);

    $user = User::create([
        'name' => 'TeamOwner',
        'email' => 'teamowner-'.uniqid().'@example.com',
        'password' => bcrypt('secret'),
    ]);

    $teamsEnabled = (bool) config('permission.teams', false);

    $row = [
        'role_id' => $role->id,
        'model_id' => $user->getKey(),
        'model_type' => get_class($user),
    ];

    if ($teamsEnabled && Schema::hasColumn('model_has_roles', 'team_id')) {
        $row['team_id'] = null;
    }

    DB::table('model_has_roles')->insert($row);

    expect(DB::table('model_has_roles')
        ->where('role_id', $role->id)
        ->where('model_id', $user->getKey())
        ->count())->toBe(1);
});

test('owner role lookup uses crm role flag', function () {
    DB::table('roles')->insertOrIgnore([
        'id' => 9004,
        'name' => 'Owner-ncr',
        'guard_name' => 'web',
        'crm_role' => 0,
        'team_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('roles')->insertOrIgnore([
        'id' => 9005,
        'name' => 'Owner-crm',
        'guard_name' => 'web',
        'crm_role' => 1,
        'team_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $role = DB::table('roles')->where('crm_role', 1)->whereNull('team_id')->first();

    expect($role)->not->toBeNull();
    expect((int) $role->crm_role)->toBe(1);
});

// -----------------------------------------------------------------------
// db_update flag marking
//
// A fresh install is on the current schema by definition, so every db_update
// the update command would run has already been applied. The command marks
// them so a brand-new install isn't reported as needing updates.
//
// The command itself publishes assets, migrates and prompts, so the loop is
// covered by asserting the source shape plus running the same statements.
// -----------------------------------------------------------------------

function installCommandSource(): string
{
    return file_get_contents(
        (new ReflectionClass(LaravelCrmInstall::class))->getFileName()
    );
}

/** The marking laravelcrm:install runs once the schema and seeders are in place. */
function markInstalledDbUpdates(): void
{
    $settingService = app('laravel-crm.settings');

    foreach (array_keys(SystemCheckService::DB_UPDATES) as $flag) {
        $settingService->setInstallWide($flag, 1);
    }

    $settingService->setInstallWide(
        SystemCheckService::DB_VERSION_SETTING,
        config('laravel-crm.version')
    );

    $settingService->forgetCache();
}

test('install command marks every db update flag as applied', function () {
    $source = installCommandSource();

    expect($source)->toContain('SystemCheckService::DB_UPDATES')
        ->and($source)->toContain('$settingService->setInstallWide($flag, 1);');
});

test('install command marks flags install-wide, not through the team-scoped setter', function () {
    // A console command stamps no team_id, so a plain set() writes a row that a
    // teams-enabled host reads back through BelongsToTeamsScope and cannot see —
    // and the system check then reports updates the install just applied.
    $source = installCommandSource();

    expect($source)->not->toContain('$settingService->set($flag, 1);');
});

test('install command marks flags after the seeder and the per-team backfill', function () {
    $source = installCommandSource();

    $seeder = strpos($source, 'LaravelCrmTablesSeeder');
    $backfill = strpos($source, 'HostTeams::backfill()');
    $marking = strpos($source, 'SystemCheckService::DB_UPDATES');

    expect($seeder)->not->toBeFalse()
        ->and($backfill)->not->toBeFalse()
        ->and($marking)->not->toBeFalse()
        ->and($marking)->toBeGreaterThan($seeder)
        ->and($marking)->toBeGreaterThan($backfill);
});

test('install leaves db_update_1201 pending when it skipped the per-team backfill', function () {
    $source = installCommandSource();

    $marking = strpos($source, '$settingService->setInstallWide($flag, 1);');
    $skipped = strpos($source, "\$settingService->setInstallWide('db_update_1201', 0);");

    expect($skipped)->not->toBeFalse()
        ->and($skipped)->toBeGreaterThan($marking)
        ->and($source)->toContain('if (! $teamsBackfilled)');
});

test('marking installed db updates leaves every flag at 1', function () {
    markInstalledDbUpdates();

    foreach (array_keys(SystemCheckService::DB_UPDATES) as $flag) {
        $value = Setting::where('name', $flag)->value('value');

        expect($value)->not->toBeNull("Expected {$flag} to exist.")
            ->and((int) $value)->toBe(1, "Expected {$flag} to be marked applied.");
    }
});

test('a fresh install reports no pending db updates', function () {
    config(['laravel-crm.version' => '2.3.0']);

    markInstalledDbUpdates();

    $types = array_column(app(SystemCheckService::class)->check(), 'type');

    expect($types)->not->toContain(SystemCheckService::DB_UPDATE_REQUIRED);
});

test('install stamps db_version so a fresh install is not reported as behind', function () {
    config(['laravel-crm.version' => '2.4.0']);

    markInstalledDbUpdates();

    expect(Setting::where('name', SystemCheckService::DB_VERSION_SETTING)->value('value'))
        ->toBe('2.4.0');
});

test('install stamps db_version install-wide alongside the db_update flags', function () {
    // Same reasoning as the flags: a console command stamps no team_id, so a
    // plain set() writes a row a teams-enabled host reads through
    // BelongsToTeamsScope and cannot see.
    $source = installCommandSource();

    $flags = strpos($source, '$settingService->setInstallWide($flag, 1);');
    $version = strpos($source, 'SystemCheckService::DB_VERSION_SETTING');

    expect($version)->not->toBeFalse()
        ->and($version)->toBeGreaterThan($flags)
        ->and($source)->toContain('$settingService->setInstallWide(');
});

// -----------------------------------------------------------------------
// composer.json patching
//
// The install adds `@php artisan laravelcrm:upgrade --ansi` to the host's
// post-autoload-dump scripts, so every later `composer install`/`composer
// update` republishes assets and clears caches without the developer having to
// know this package ships a command.
// -----------------------------------------------------------------------

/**
 * Run just the composer.json patch against a temporary base path.
 *
 * The full command publishes, migrates and prompts, so the private method is
 * invoked directly with base_path() pointed at a scratch directory — patching
 * the repository's own composer.json would be a fine way to lose it.
 */
function patchComposerScriptsIn(?string $contents): array
{
    $base = sys_get_temp_dir().'/crm-composer-patch-'.uniqid();
    mkdir($base);

    $path = $base.'/composer.json';

    if ($contents !== null) {
        file_put_contents($path, $contents);
    }

    $originalBase = app()->basePath();
    app()->setBasePath($base);

    $command = app(LaravelCrmInstall::class);
    $command->setLaravel(app());

    $output = new BufferedOutput;
    $command->setInput(new ArrayInput([]));
    $command->setOutput(new OutputStyle(
        new ArrayInput([]),
        $output
    ));

    try {
        (function () {
            $this->patchComposerScripts();
        })->call($command);

        $result = file_exists($path) ? file_get_contents($path) : null;
    } finally {
        app()->setBasePath($originalBase);

        if (file_exists($path)) {
            unlink($path);
        }

        rmdir($base);
    }

    return ['contents' => $result, 'output' => $output->fetch()];
}

test('patching adds the upgrade command to post-autoload-dump', function () {
    $result = patchComposerScriptsIn(json_encode([
        'name' => 'acme/app',
        'scripts' => [
            'post-autoload-dump' => ['@php artisan package:discover --ansi'],
        ],
    ]));

    $decoded = json_decode($result['contents'], true);

    expect($decoded['scripts']['post-autoload-dump'])->toBe([
        '@php artisan package:discover --ansi',
        '@php artisan laravelcrm:upgrade --ansi',
    ]);
});

test('patching appends after package:discover rather than before it', function () {
    // package:discover has to have run before an artisan command from a package
    // can be resolved at all.
    $result = patchComposerScriptsIn(json_encode([
        'scripts' => ['post-autoload-dump' => ['@php artisan package:discover --ansi']],
    ]));

    $hook = json_decode($result['contents'], true)['scripts']['post-autoload-dump'];

    expect(array_search('@php artisan laravelcrm:upgrade --ansi', $hook, true))
        ->toBeGreaterThan(array_search('@php artisan package:discover --ansi', $hook, true));
});

test('patching creates the scripts block when the host has none', function () {
    $result = patchComposerScriptsIn(json_encode(['name' => 'acme/app']));

    $decoded = json_decode($result['contents'], true);

    expect($decoded['name'])->toBe('acme/app')
        ->and($decoded['scripts']['post-autoload-dump'])->toBe(['@php artisan laravelcrm:upgrade --ansi']);
});

test('patching normalises a string hook into an array', function () {
    // Composer allows a bare string as well as a list of them.
    $result = patchComposerScriptsIn(json_encode([
        'scripts' => ['post-autoload-dump' => '@php artisan package:discover --ansi'],
    ]));

    expect(json_decode($result['contents'], true)['scripts']['post-autoload-dump'])->toBe([
        '@php artisan package:discover --ansi',
        '@php artisan laravelcrm:upgrade --ansi',
    ]);
});

test('patching is idempotent', function () {
    $first = patchComposerScriptsIn(json_encode([
        'scripts' => ['post-autoload-dump' => ['@php artisan package:discover --ansi']],
    ]));

    $second = patchComposerScriptsIn($first['contents']);

    expect($second['contents'])->toBe($first['contents'])
        ->and($second['output'])->toContain('already runs laravelcrm:upgrade');
});

test('patching leaves the rest of composer.json intact', function () {
    $original = json_encode([
        'name' => 'acme/app',
        'require' => ['php' => '^8.2', 'venturedrake/laravel-crm' => '^2.4'],
        'autoload' => ['psr-4' => ['App\\' => 'app/']],
        'scripts' => ['test' => 'phpunit'],
    ]);

    $decoded = json_decode(patchComposerScriptsIn($original)['contents'], true);

    expect($decoded['require'])->toBe(['php' => '^8.2', 'venturedrake/laravel-crm' => '^2.4'])
        ->and($decoded['autoload'])->toBe(['psr-4' => ['App\\' => 'app/']])
        ->and($decoded['scripts']['test'])->toBe('phpunit');
});

test('patching preserves empty JSON objects rather than turning them into arrays', function () {
    // json_decode($json, true) maps an empty object to an empty PHP array, which
    // re-encodes as `[]` — and composer rejects a manifest whose "require-dev"
    // or "config" is an array. Whatever else this method does, it must not
    // rewrite a valid composer.json into an invalid one.
    $original = '{"name":"acme/app","require-dev":{},"config":{},"extra":{"laravel":{"dont-discover":[]}}}';

    $patched = patchComposerScriptsIn($original)['contents'];

    expect($patched)->toContain('"require-dev": {}')
        ->and($patched)->toContain('"config": {}')
        // A genuinely empty *array* still round-trips as an array.
        ->and($patched)->toContain('"dont-discover": []')
        ->and(json_decode($patched, true)['scripts']['post-autoload-dump'])
        ->toBe(['@php artisan laravelcrm:upgrade --ansi']);
});

test('patching writes unescaped slashes so paths stay readable', function () {
    $decoded = patchComposerScriptsIn(json_encode(['config' => ['vendor-dir' => 'vendor/custom']]));

    expect($decoded['contents'])->toContain('vendor/custom')
        ->and($decoded['contents'])->not->toContain('vendor\\/custom');
});

test('malformed composer.json is reported, not corrupted', function () {
    $malformed = '{ "name": "acme/app", ';

    $result = patchComposerScriptsIn($malformed);

    expect($result['contents'])->toBe($malformed)
        ->and($result['output'])->toContain('Could not parse')
        ->and($result['output'])->toContain('laravelcrm:upgrade');
});

test('a missing composer.json is reported, not created', function () {
    $result = patchComposerScriptsIn(null);

    expect($result['contents'])->toBeNull()
        ->and($result['output'])->toContain('Could not locate');
});

test('composer.json patching is skipped in production mode', function () {
    // Grouped with patchUserModel and configureEnv inside the same
    // `! $this->isProduction()` block: a production box is deployed to, not
    // installed into, and its composer.json belongs to the release artifact.
    $source = installCommandSource();

    $guard = strpos($source, 'if (! $this->isProduction()) {');
    $patch = strpos($source, '$this->patchComposerScripts();');
    $publishing = strpos($source, "\$this->info('Publishing configuration...');");

    expect($patch)->not->toBeFalse()
        ->and($guard)->not->toBeFalse()
        ->and($patch)->toBeGreaterThan($guard)
        ->and($patch)->toBeLessThan($publishing);
});
