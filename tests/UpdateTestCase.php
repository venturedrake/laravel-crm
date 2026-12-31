<?php

namespace VentureDrake\LaravelCrm\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use ReflectionProperty;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/**
 * Runs laravelcrm:update for real: the real migrations, seeders and backfills
 * against a host database that starts with only its own tables.
 */
abstract class UpdateTestCase extends ScratchDatabasePathTestCase
{
    /**
     * Stubs with raw MySQL statements. The test database is SQLite, so the
     * host starts with these recorded as run.
     *
     * @var list<string>
     */
    private const MYSQL_ONLY = [
        'alter_type_on_laravel_crm_phones_table',
        'alter_type_on_laravel_crm_fields_table',
    ];

    /** Output of the last runUpdate(). */
    public string $output = '';

    /** @var array<string, string> The publish map of a host with nothing published. */
    private array $mintedMap = [];

    protected function setUp(): void
    {
        $this->forgetGuardableColumns();

        parent::setUp();
    }

    /**
     * Eloquent keeps the columns of a guarded model's table for the whole
     * process, and leaves others out of a create() without a word. The roles
     * table has a team column in some tests and not in others.
     */
    public function forgetGuardableColumns(): void
    {
        (new ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    protected function defineDatabaseMigrations(): void
    {
        // The scratch directory is empty when the provider boots.
        $this->mintedMap = ServiceProvider::pathsToPublish(LaravelCrmServiceProvider::class, 'migrations');

        $repository = app('migration.repository');
        $repository->createRepository();

        foreach ($this->mintedMap as $stub => $target) {
            if (in_array(basename($stub, '.php.stub'), self::MYSQL_ONLY, true)) {
                $repository->log(basename($target, '.php'), 1);
            }
        }

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->unsignedBigInteger('current_team_id')->nullable();
            $table->timestamps();
        });

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->default(0);
            $table->string('name');
            $table->timestamps();
        });
    }

    /**
     * Run laravelcrm:update the way a new process would.
     */
    public function runUpdate(): int
    {
        $this->rebuildPublishMap();

        app('laravel-crm.settings')->forgetCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $exitCode = Artisan::call('laravelcrm:update', ['--force' => true]);

        $this->output = Artisan::output();

        return $exitCode;
    }

    /**
     * An up-to-date install. The first update on an empty database is one.
     */
    public function installCrm(): void
    {
        expect($this->runUpdate())->toBe(0, $this->output);
    }

    public function enableTeams(?string $teamModel = HostTeam::class): void
    {
        config([
            'laravel-crm.teams' => true,
            'permission.teams' => true,
            'laravel-crm.host_team_model' => $teamModel,
        ]);

        app()->forgetInstance(PermissionRegistrar::class);
    }

    public function createTeam(string $name): int
    {
        return DB::table('teams')->insertGetId(['name' => $name]);
    }

    /**
     * Give a team what releases up to 2.7.9 gave every team: a copy of the
     * shared roles, with their CRM permissions.
     *
     * @return array<string, int> role ids by name
     */
    public function copyRolesToTeam(int $teamId, array $names = ['Owner', 'Admin', 'Manager', 'Employee']): array
    {
        [$roleKey, $permissionKey] = [app(PermissionRegistrar::class)->pivotRole, app(PermissionRegistrar::class)->pivotPermission];
        $ids = [];

        foreach ($names as $name) {
            $shared = DB::table('roles')->where('name', $name)->whereNull('team_id')->first();
            $ids[$name] = DB::table('roles')->insertGetId([
                'name' => $name, 'guard_name' => $shared->guard_name, 'crm_role' => 1, 'team_id' => $teamId,
            ]);

            DB::table('role_has_permissions')->insertUsing([$permissionKey, $roleKey], DB::table('role_has_permissions')
                ->where($roleKey, $shared->id)
                ->whereIn($permissionKey, DB::table('permissions')->where('crm_permission', 1)->select('id'))
                ->select($permissionKey)
                ->selectRaw((string) $ids[$name]));
        }

        return $ids;
    }

    /** A user with CRM access, whose current team is this one. */
    public function createMember(int $teamId, ?string $role = null, string $name = 'Ann'): UserWithSpatieRoles
    {
        $user = UserWithSpatieRoles::forceCreate([
            'name' => $name,
            'email' => strtolower($name).uniqid().'@example.com',
            'password' => 'secret',
            'crm_access' => 1,
            'current_team_id' => $teamId,
        ]);

        if ($role) {
            $this->assignRoleId($user, Role::resolveForTeam($role, $teamId)->id, $teamId);
        }

        return $user;
    }

    public function assignRoleId(Model $user, int $roleId, int $teamId): void
    {
        DB::table('model_has_roles')->insert([
            'role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $teamId,
        ]);
    }

    /** Sign in the way a new request would. */
    public function actingInTeam(Model $user): Model
    {
        $user = $user::find($user->id);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->current_team_id);
        $this->actingAs($user);

        return $user;
    }

    /** @return list<int|null> the roles a user is assigned in a team, straight from the table */
    public function assignedRoles(Model $user, int $teamId): array
    {
        return DB::table('model_has_roles')->where(['model_id' => $user->id, 'team_id' => $teamId])->orderBy('role_id')->pluck('role_id')->all();
    }

    /**
     * The permissions a role holds. With teams on, the global role's unless a
     * team is given.
     *
     * @return list<string>
     */
    public function rolePermissions(string $role, ?int $teamId = null): array
    {
        return DB::table('role_has_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('role_id', $this->roleId($role, $teamId))
            ->orderBy('permissions.name')
            ->pluck('permissions.name')
            ->all();
    }

    public function revokeFromRole(string $role, string $permission, ?int $teamId = null): void
    {
        $deleted = DB::table('role_has_permissions')
            ->where('role_id', $this->roleId($role, $teamId))
            ->where('permission_id', DB::table('permissions')->where('name', $permission)->value('id'))
            ->delete();

        expect($deleted)->toBe(1, "{$role} did not have {$permission}.");
    }

    /** Put the database back to before the release that added a permission. */
    public function forgetPermission(string $permission): void
    {
        $id = DB::table('permissions')->where('name', $permission)->value('id');

        expect($id)->not->toBeNull();

        DB::table('role_has_permissions')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }

    private function roleId(string $role, ?int $teamId): ?int
    {
        return DB::table('roles')
            ->where('name', $role)
            ->when(config('permission.teams'), fn ($query) => $query->where('team_id', $teamId))
            ->value('id');
    }

    public function migrationsPath(string $file = ''): string
    {
        return database_path('migrations').DIRECTORY_SEPARATOR.$file;
    }

    /** The published copy of a stub, by its name without the timestamp. */
    public function publishedFile(string $name): string
    {
        $files = glob($this->migrationsPath('????_??_??_??????_'.$name.'.php'));

        expect($files)->toHaveCount(1, "Expected one published {$name}.");

        return $files[0];
    }

    /** Make every insert into a table fail, for the rows matching a condition. */
    public function failInserts(string $table, string $condition): void
    {
        DB::unprepared("CREATE TRIGGER simulated_failure BEFORE INSERT ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Simulated failure'); END");
    }

    public function stopFailingInserts(): void
    {
        DB::unprepared('DROP TRIGGER simulated_failure');
    }

    /** Write a migration that creates a table, as a host would. */
    public function writeTableMigration(string $file, string $table): string
    {
        $path = str_contains($file, DIRECTORY_SEPARATOR) ? $file : $this->migrationsPath($file);

        (new Filesystem)->put($path, <<<PHP
            <?php

            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Database\\Schema\\Blueprint;
            use Illuminate\\Support\\Facades\\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::create('{$table}', fn (Blueprint \$table) => \$table->id());
                }
            };
            PHP);

        return $path;
    }

    /** @return list<string> */
    public function ranMigrations(): array
    {
        return DB::table('migrations')->orderBy('id')->pluck('migration')->all();
    }

    /** @return array<string, string> */
    public function migrationFiles(): array
    {
        $files = [];

        foreach (glob($this->migrationsPath('*')) as $file) {
            $files[basename($file)] = md5_file($file);
        }

        return $files;
    }

    public function scratchPath(string $path): string
    {
        return $this->scratchDatabasePath.DIRECTORY_SEPARATOR.$path;
    }

    /**
     * Every row in the database, without the timestamps.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function databaseRows(): array
    {
        $rows = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $rows[$table] = DB::table($table)->get()
                ->map(fn ($row) => array_diff_key((array) $row, ['created_at' => 1, 'updated_at' => 1]))
                ->all();
        }

        return $rows;
    }

    /**
     * The provider resolves published migration names at boot, from the files
     * on disk. Resolve them again so files a test wrote since are seen.
     */
    private function rebuildPublishMap(): void
    {
        foreach ($this->mintedMap as $stub => $minted) {
            $name = preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($minted));
            $target = glob($this->migrationsPath('*_'.$name))[0] ?? $minted;

            ServiceProvider::$publishGroups['migrations'][$stub] = $target;
            ServiceProvider::$publishes[LaravelCrmServiceProvider::class][$stub] = $target;
        }
    }
}
