<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Services\SystemCheckService;

/**
 * laravelcrm:update publishes and runs the CRM's own migrations only, and
 * never rewrites a migration file the host has already run or may own.
 */
function crmBannerTypes(): array
{
    app('laravel-crm.settings')->forgetCache();

    return array_column(app(SystemCheckService::class)->check(), 'type');
}

test('an edited migration that has already run is left alone and reported', function () {
    $this->installCrm();

    $file = $this->publishedFile('create_laravel_crm_products_table');
    file_put_contents($file, file_get_contents($file)."\n\$hostEdit = true;\n");

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(file_get_contents($file))->toEndWith("\n\$hostEdit = true;\n")
        ->and($this->output)->toContain(basename($file));
});

test('a file that differs only in line endings is not reported', function (string $name) {
    $this->installCrm();

    $file = $this->publishedFile($name);
    file_put_contents($file, str_replace("\n", "\r\n", str_replace("\r\n", "\n", file_get_contents($file))));

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain(basename($file));
})->with([
    'create_laravel_crm_products_table',
    // The one with text over several lines, where the line endings are part of it.
    'seed_laravel_crm_email_templates',
]);

test('a published copy that a formatter has changed still counts as ours', function (string $published) {
    $name = substr($published, 18);
    // What Pint does: imports, quotes, braces, spacing, comments.
    $target = $this->migrationsPath($published.'.php');
    $code = file_get_contents(__DIR__.'/../../database/migrations/'.$name.'.php.stub');
    preg_match_all('/^use .*;$/m', $code, $imports);
    $code = str_replace(implode("\n", $imports[0]), implode("\n", array_reverse($imports[0])), $code);
    $code = str_replace(['"description"', "\n        {\n", '//$table', '\\Exception'], ["'description'", " {\n", '// $table', 'Exception'], $code);
    // And with its psr12 preset.
    $code = str_replace("new class extends Migration\n{", 'new class () extends Migration {', $code);
    file_put_contents($target, rtrim($code)."\n");
    $written = file_get_contents($target);
    expect($written)->not->toBe(file_get_contents(__DIR__.'/../../database/migrations/'.$name.'.php.stub'));

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(file_get_contents($target))->toBe($written)
        ->and($this->ranMigrations())->toContain(basename($target, '.php'))
        ->and($this->output)->not->toContain('share a name with a Laravel CRM migration');
})->with([
    // The names they are published under: one class cannot come from two files.
    '2024_01_01_000001_create_permission_tables',
    '2024_01_01_000005_add_fields_to_roles_permissions_tables',
    '2024_01_01_000022_create_devices_table',
]);

test('a heredoc that a formatter has made a nowdoc is not reported', function () {
    $this->installCrm();

    // Pint's default preset does this where the text has nothing to fill in.
    $file = $this->publishedFile('seed_laravel_crm_email_templates');
    $code = file_get_contents($file);
    file_put_contents($file, str_replace('<<<HTML', "<<<'HTML'", $code));
    expect(file_get_contents($file))->not->toBe($code);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain(basename($file));
});

test('a heredoc with other text is still reported', function () {
    $this->installCrm();

    $file = $this->publishedFile('seed_laravel_crm_email_templates');
    $code = file_get_contents($file);
    file_put_contents($file, preg_replace('/<<<HTML\n/', "<<<'HTML'\n<p>Ours</p>\n", $code, 1));

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain(basename($file));
});

test('the columns the CRM needs are added when the host has migrations of the same name', function () {
    $this->writeTableMigration('2023_05_05_000000_add_fields_to_roles_permissions_tables.php', 'host_a');
    $this->writeTableMigration('2023_05_05_000001_add_mailing_list_to_users_table.php', 'host_b');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(Schema::hasColumns('roles', ['description', 'crm_role']))->toBeTrue()
        ->and(Schema::hasColumns('permissions', ['description', 'crm_permission']))->toBeTrue()
        ->and(Schema::hasColumn('users', 'mailing_list'))->toBeTrue()
        ->and(Schema::hasTable('host_a'))->toBeFalse()
        ->and(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasTable('host_a'))->toBeTrue();
});

test('a table that only queries can reach is not reported as missing', function () {
    // SQLite's stand-in for `database.table`, which hasTable() does not see on
    // Laravel 11 with MySQL.
    DB::statement("ATTACH DATABASE ':memory:' AS shared");
    DB::statement('CREATE TABLE shared.host_cache (key TEXT PRIMARY KEY, value TEXT, expiration INTEGER)');
    config(['cache.stores.db' => ['driver' => 'database', 'connection' => null, 'table' => 'shared.host_cache'], 'permission.cache.store' => 'db']);

    expect($this->runUpdate())->toBe(0, $this->output);
});

test('at most ten changed migrations are listed', function () {
    $this->installCrm();

    foreach (array_slice(glob($this->migrationsPath('*_laravel_crm_*.php')), 0, 12) as $file) {
        file_put_contents($file, file_get_contents($file)."\n\$hostEdit = true;\n");
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(substr_count($this->output, '  - 2024_'))->toBe(10)
        ->and($this->output)->toContain('... and 2 more.');
});

test('a host-owned create_devices_table is neither overwritten nor run', function () {
    $file = $this->writeTableMigration('2023_05_05_000000_create_devices_table.php', 'devices');
    $contents = file_get_contents($file);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(file_get_contents($file))->toBe($contents)
        ->and($this->ranMigrations())->not->toContain('2023_05_05_000000_create_devices_table')
        ->and(Schema::hasTable('devices'))->toBeFalse()
        ->and($this->output)->toContain('2023_05_05_000000_create_devices_table.php')
        // The rest of the update still happened.
        ->and(Schema::hasTable('crm_leads'))->toBeTrue()
        ->and(crmBannerTypes())->not->toContain(SystemCheckService::DB_UPDATE_REQUIRED);
});

test('a host-owned create_devices_table that has run is left alone', function () {
    $file = $this->writeTableMigration('2023_05_05_000000_create_devices_table.php', 'devices');
    $contents = file_get_contents($file);
    Schema::create('devices', fn ($table) => $table->id());
    app('migration.repository')->log('2023_05_05_000000_create_devices_table', 1);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(file_get_contents($file))->toBe($contents)
        ->and(glob($this->migrationsPath('*_create_devices_table.php')))->toBe([$file]);
});

test('a host migration whose name only ends like one of ours is not touched', function () {
    $file = $this->writeTableMigration('2023_05_05_000000_re_create_permission_tables.php', 'host_permissions');
    $contents = file_get_contents($file);

    // The provider's publish map points our stub at the host's file. It gets
    // its own file instead, in time for the stubs that alter the same tables.
    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(file_get_contents($file))->toBe($contents)
        ->and(Schema::hasTable('host_permissions'))->toBeFalse()
        ->and(Schema::hasColumn('permissions', 'crm_permission'))->toBeTrue()
        ->and($this->ranMigrations())->toContain('2024_01_01_000001_create_permission_tables');
});

test('pending host and third-party migrations are not run', function () {
    $this->writeTableMigration('2025_01_01_000000_create_widgets_table.php', 'widgets');

    $package = $this->scratchPath('other-package');
    mkdir($package);
    $this->writeTableMigration($package.'/2025_01_01_000001_create_gadgets_table.php', 'gadgets');
    app('migrator')->path($package);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(Schema::hasTable('widgets'))->toBeFalse()
        ->and(Schema::hasTable('gadgets'))->toBeFalse()
        ->and($this->output)->toContain('2 other pending migration')
        ->and($this->output)->toContain('php artisan migrate');
});

test('an empty database is refused before anything runs, and works after migrate', function () {
    Schema::drop('teams');
    Schema::drop('users');
    file_put_contents($this->migrationsPath('0001_01_01_000000_create_users_table.php'), <<<'PHP'
        <?php

        return new class extends Illuminate\Database\Migrations\Migration
        {
            public function up(): void
            {
                Illuminate\Support\Facades\Schema::create('users', function ($table) {
                    $table->id();
                    $table->string('name');
                    $table->string('email')->unique();
                    $table->string('password');
                    $table->timestamps();
                });
            }
        };
        PHP);
    $ran = $this->ranMigrations();

    expect($this->runUpdate())->toBe(1)
        ->and($this->output)->toContain('users')
        ->and($this->output)->toContain('php artisan migrate')
        ->and($this->ranMigrations())->toBe($ran)
        ->and(Schema::hasTable('crm_settings'))->toBeFalse();

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output())
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and($this->rolePermissions('Owner'))->not->toBeEmpty();
});

test('a missing cache table is reported before anything runs', function (array $config) {
    config($config + ['cache.stores.db' => ['driver' => 'database', 'connection' => null, 'table' => 'host_cache']]);

    // Not runUpdate(), which clears the settings cache itself.
    expect(Artisan::call('laravelcrm:update', ['--force' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('host_cache')
        ->and(Schema::hasTable('crm_settings'))->toBeFalse();
})->with([
    'default store' => [['cache.default' => 'db']],
    'permission store' => [['permission.cache.store' => 'db']],
]);

test("a pending create_permission_tables of the host's own is asked for first", function () {
    $this->writeTableMigration('2023_05_05_000000_create_permission_tables.php', 'roles');

    expect($this->runUpdate())->toBe(1)
        ->and($this->output)->toContain('have not run yet: roles.')
        ->and(Schema::hasTable('crm_settings'))->toBeFalse();
});

test("a pending create_xero_tokens_table of the host's own is asked for first", function () {
    // Our add_team_id_to_xero_tokens_table needs the table, and failed on it
    // after forty other migrations had run.
    $this->writeTableMigration('2023_05_05_000000_create_xero_tokens_table.php', 'xero_tokens');
    $ran = $this->ranMigrations();

    expect($this->runUpdate())->toBe(1)
        ->and($this->output)->toContain('have not run yet: xero_tokens.')
        ->and($this->ranMigrations())->toBe($ran);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output())
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and(Schema::hasColumn('xero_tokens', 'team_id'))->toBeTrue();
});

test('migrations published with a five-digit time are recognised as run', function (array $names) {
    $this->installCrm();

    // As 0.2.4 to 0.6.2 wrote them in the first seconds of a minute.
    foreach ($names as $order => $name) {
        $file = $this->publishedFile($name);
        $old = '2021_05_04_1015'.$order.'_'.$name;
        rename($file, $this->migrationsPath($old.'.php'));
        DB::table('migrations')->where('migration', basename($file, '.php'))->update(['migration' => $old]);
    }
    [$files, $ran] = [$this->migrationFiles(), $this->ranMigrations()];

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->migrationFiles())->toBe($files)
        ->and($this->ranMigrations())->toBe($ran);
})->with([
    'one' => [[7 => 'add_team_id_to_laravel_crm_tables']],
    'neighbours' => [[3 => 'create_laravel_crm_tables', 4 => 'create_laravel_crm_settings_table', 5 => 'add_fields_to_roles_permissions_tables']],
]);

test('a CRM migration the host has run under a longer name is not run again', function (string $name, Closure $rename) {
    $this->installCrm();

    $file = $this->publishedFile($name);
    $old = $rename(basename($file, '.php'), $name);
    rename($file, $this->migrationsPath($old.'.php'));
    DB::table('migrations')->where('migration', basename($file, '.php'))->update(['migration' => $old]);
    [$files, $ran] = [$this->migrationFiles(), $this->ranMigrations()];

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->migrationFiles())->toBe($files)
        ->and($this->ranMigrations())->toBe($ran);
})->with([
    'renamed by the host' => ['create_laravel_crm_products_table', fn (string $file, string $name) => str_replace($name, 'crm_'.$name, $file)],
    'as 0.2.3 published it' => ['create_laravel_crm_settings_table', fn (string $file, string $name) => '2021_04_23_100300_2_'.$name],
    'with a name that does not mention the CRM' => ['create_devices_table', fn (string $file, string $name) => str_replace($name, 'crm_'.$name, $file)],
]);

/** Undo a CRM migration, and give its file a longer name. */
function renamePendingMigration(object $test, string $name, string $table, string $prefix, ?Closure $edit = null): string
{
    Schema::drop($table);
    $file = $test->publishedFile($name);
    DB::table('migrations')->where('migration', basename($file, '.php'))->delete();

    $renamed = str_replace($name, $prefix.$name, $file);
    file_put_contents($renamed, $edit ? $edit(file_get_contents($file)) : file_get_contents($file));
    unlink($file);

    return $renamed;
}

test('a CRM migration under a longer name is run as it is', function (string $name, string $table, ?Closure $edit) {
    $this->installCrm();
    $renamed = renamePendingMigration($this, $name, $table, 'crm_', $edit);
    $files = $this->migrationFiles();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->not->toContain('do not belong to Laravel CRM')
        ->and($this->migrationFiles())->toBe($files)
        ->and($this->ranMigrations())->toContain(basename($renamed, '.php'))
        ->and(Schema::hasTable($table))->toBeTrue()
        ->and(Artisan::call('migrate', ['--force' => true]))->toBe(0, Artisan::output());
})->with([
    'without a class name' => ['create_laravel_crm_feature_votes_table', 'crm_feature_votes', null],
    'with its class renamed too' => [
        'create_laravel_crm_contact_contact_type_table', 'crm_contact_contact_type',
        fn (string $code) => str_replace('class CreateLaravelCrmContactContactTypeTable', 'class CrmCreateLaravelCrmContactContactTypeTable', $code),
    ],
]);

test('a CRM migration under a longer name that cannot run is reported as a second copy', function () {
    $this->installCrm();
    // Only the file is renamed, so `migrate` would look for another class.
    $renamed = renamePendingMigration($this, 'create_laravel_crm_contact_contact_type_table', 'crm_contact_contact_type', 'crm_');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(Schema::hasTable('crm_contact_contact_type'))->toBeTrue()
        ->and($this->output)->toContain('second copies')
        ->and($this->output)->toContain(basename($renamed))
        ->and($this->output)->not->toContain('do not belong to Laravel CRM');
});

test('a pending migration with the code of a generic CRM one, under a longer name, is the host\'s', function () {
    $this->installCrm();
    // For a tenant database, say.
    $file = $this->migrationsPath('2027_05_05_000000_tenant_create_xero_tokens_table.php');
    file_put_contents($file, str_replace(
        'class CreateXeroTokensTable',
        'class TenantCreateXeroTokensTable',
        file_get_contents($this->publishedFile('create_xero_tokens_table'))
    ));
    $files = $this->migrationFiles();

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('do not belong to Laravel CRM')
        ->and($this->output)->not->toContain('second copies')
        ->and($this->migrationFiles())->toBe($files)
        ->and($this->ranMigrations())->not->toContain(basename($file, '.php'));
});

test('a host migration that rebuilds a CRM table is not taken for a copy', function () {
    $this->installCrm();
    $file = $this->writeTableMigration('2027_05_05_000000_re_create_laravel_crm_feature_votes_table.php', 'host_votes');

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('do not belong to Laravel CRM')
        ->and($this->output)->not->toContain('second copies')
        ->and($this->ranMigrations())->not->toContain(basename($file, '.php'));
});

test('an installed CRM is updated when the host no longer has a users table', function () {
    $this->installCrm();
    // Renamed since, or on another connection.
    Schema::rename('users', 'accounts');

    expect($this->runUpdate())->toBe(0, $this->output);
});

test('nothing is said about other migrations when none are pending', function () {
    $this->installCrm();

    expect($this->output)->not->toContain('other pending migration');
});

test('squashed migrations are not published again', function () {
    $this->installCrm();

    foreach (glob($this->migrationsPath('*.php')) as $file) {
        unlink($file);
    }

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->migrationFiles())->toBe([])
        ->and($this->ranMigrations())->toHaveCount(count(array_unique($this->ranMigrations())));
});

test('an outdated CRM migration that has not run is replaced and run', function () {
    $name = '2024_01_01_000203_create_laravel_crm_features_table';
    file_put_contents($this->migrationsPath($name.'.php'), <<<'PHP'
        <?php

        return new class extends Illuminate\Database\Migrations\Migration
        {
            public function up(): void
            {
                throw new RuntimeException('outdated stub');
            }
        };
        PHP);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->ranMigrations())->toContain($name)
        ->and(Schema::hasTable('crm_features'))->toBeTrue();
});

test('a second copy of a migration that has already run is reported, not run', function () {
    $this->installCrm();

    $copy = '2025_02_02_000000_create_laravel_crm_features_table';
    copy($this->publishedFile('create_laravel_crm_features_table'), $this->migrationsPath($copy.'.php'));

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->ranMigrations())->not->toContain($copy)
        ->and($this->output)->toContain($copy)
        ->and($this->output)->toContain('Delete the 1 second copies above.')
        ->and($this->output)->not->toContain('Do not just delete the')
        ->and(crmBannerTypes())->not->toContain(SystemCheckService::DB_UPDATE_REQUIRED);
});

test('the only copy of a migration that has run under another timestamp is not one to delete', function (string $name) {
    $this->installCrm();

    // Up to 2.3.0 files were dated by when they were published. These were not
    // committed, and another database's were.
    $file = $this->publishedFile($name);
    DB::table('migrations')->where('migration', basename($file, '.php'))->update(['migration' => '2023_03_03_030303_'.$name]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->ranMigrations())->not->toContain(basename($file, '.php'))
        ->and($this->output)->toContain(basename($file))
        ->and($this->output)->toContain('Do not just delete the')
        ->and($this->output)->toContain('schema:dump')
        ->and($this->output)->not->toContain('second copies')
        ->and($this->output)->not->toContain('do not belong to Laravel CRM')
        ->and(crmBannerTypes())->not->toContain(SystemCheckService::DB_UPDATE_REQUIRED);
})->with(['create_laravel_crm_features_table', 'create_devices_table']);

test('a host migration that ends in the name of a CRM one is not taken for its original', function (string $name) {
    $this->installCrm();

    $file = $this->publishedFile($name);
    DB::table('migrations')->where('migration', basename($file, '.php'))->update(['migration' => '2023_03_03_030303_'.$name]);
    $host = $this->writeTableMigration('2023_04_04_040404_backfill_and_'.$name.'.php', 'host_backfill');
    DB::table('migrations')->insert(['migration' => basename($host, '.php'), 'batch' => 1]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain(basename($file))
        ->and($this->output)->toContain('Do not just delete the')
        ->and($this->output)->not->toContain('second copies');
})->with(['create_laravel_crm_features_table', 'create_devices_table']);

test('an original in another migrations folder counts', function () {
    $this->installCrm();

    $file = $this->publishedFile('create_laravel_crm_features_table');
    $original = '2023_03_03_030303_create_laravel_crm_features_table';
    mkdir($this->migrationsPath('crm'));
    copy($file, $this->migrationsPath('crm/'.$original.'.php'));
    DB::table('migrations')->where('migration', basename($file, '.php'))->update(['migration' => $original]);
    app('migrator')->path($this->migrationsPath('crm'));

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('second copies')
        ->and($this->output)->not->toContain('Do not just delete the');
});

test('every copy is named, so that none is dealt with in the wrong way', function () {
    $this->installCrm();
    DB::table('migrations')->where('migration', 'like', '2024_01_01_%')->update(['migration' => DB::raw("replace(migration, '2024_01_01_', '2023_01_01_')")]);
    $files = glob($this->migrationsPath('2024_01_01_*.php'));

    expect(count($files))->toBeGreaterThan(100)
        ->and($this->runUpdate())->toBe(0, $this->output)
        ->and(substr_count($this->output, '  - 2024_'))->toBe(count($files));
});

test('a copy next to a file the host has renamed and edited is a second copy', function () {
    $this->installCrm();

    $file = $this->publishedFile('create_laravel_crm_features_table');
    $renamed = '2023_03_03_030303_crm_create_laravel_crm_features_table';
    file_put_contents($this->migrationsPath($renamed.'.php'), file_get_contents($file)."\n\$hostEdit = true;\n");
    DB::table('migrations')->where('migration', basename($file, '.php'))->update(['migration' => $renamed]);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and($this->output)->toContain('second copies')
        ->and($this->output)->toContain(basename($file))
        ->and($this->output)->not->toContain('Do not just delete the');
});

test('a migration published under a different name than its stub is recognised', function () {
    $this->installCrm();

    $name = 'add_location_to_laravel_crm_activities_table';
    DB::table('migrations')->where('migration', 'like', '%_'.$name)->delete();

    expect(crmBannerTypes())->toContain(SystemCheckService::DB_UPDATE_REQUIRED);
});

test('the publish map is in running order', function () {
    // CrmMigrations relies on it to place a stub the map has no name for.
    preg_match_all(
        "/getMigrationFileName\(\\\$filesystem, '[^']+\.php', (\d+)\)/",
        file_get_contents((new ReflectionClass(LaravelCrmServiceProvider::class))->getFileName()),
        $matches
    );

    $orders = array_map('intval', $matches[1]);
    $sorted = $orders;
    sort($sorted);

    expect($orders)->not->toBeEmpty()->toBe($sorted);
});

test('failing to write a migration stops the update', function () {
    chmod($this->migrationsPath(), 0555);

    try {
        expect($this->runUpdate())->toBe(1)
            ->and($this->output)->toContain('Laravel CRM has NOT been updated.')
            ->and(Schema::hasTable('crm_leads'))->toBeFalse();
    } finally {
        chmod($this->migrationsPath(), 0755);
    }
});

test('a second database updated in the same process gets its own migrations', function (int $behind) {
    $this->installCrm();
    $first = config('database.default');
    [$tables, $ran] = [Schema::getTableListing(schemaQualified: false), $this->ranMigrations()];

    config(['database.connections.second' => config("database.connections.{$first}")]);
    app('migrator')->setConnection('second');
    $this->defineDatabaseMigrations();

    if ($behind) {
        // Up to date but for the last stubs, and everything after them.
        $stubs = array_values(array_filter($ran, fn ($name) => file_exists($this->migrationsPath($name.'.php'))));
        sort($stubs);
        $paths = array_map(fn ($name) => $this->migrationsPath($name.'.php'), array_slice($stubs, 0, -$behind));
        app('migrator')->run($paths);
        expect(count($this->ranMigrations()))->toBeLessThan(count($stubs));
    }

    // What `migrate` leaves behind before Laravel 13.17.
    app('migrator')->getRepository()->setSource($first);

    expect($this->runUpdate())->toBe(0, $this->output)
        ->and(Schema::getTableListing(schemaQualified: false))->toEqualCanonicalizing($tables)
        ->and($this->ranMigrations())->toEqualCanonicalizing($ran);
})->with(['new' => 0, 'a few migrations behind' => 6]);

test('a second update changes no files, roles or lookup rows', function (bool $teams) {
    if ($teams) {
        $this->enableTeams();
        $this->createTeam('Acme');
    }

    $this->installCrm();
    [$files, $rows] = [$this->migrationFiles(), $this->databaseRows()];

    $this->installCrm();

    expect($this->migrationFiles())->toBe($files)
        ->and($this->databaseRows())->toEqual($rows);
})->with(['teams off' => false, 'teams on' => true]);
