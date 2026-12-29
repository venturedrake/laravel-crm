<?php

namespace VentureDrake\LaravelCrm\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Support\SharedRoles;

class LaravelCrmAddUser extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:add-user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Add or grant CRM access to a user';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $this->info('**************************************************************************');
        $this->info('*                    ADD A LARAVEL CRM USER                              *');
        $this->info('**************************************************************************');

        $userClass = class_exists('App\Models\User') ? 'App\Models\User' : 'App\User';

        if (! class_exists($userClass)) {
            $this->error('Laravel CRM requires the user model. See https://laravel.com/docs/authentication');

            return 1;
        }

        if (! Role::where('crm_role', 1)->exists()) {
            $this->error('No CRM roles found. Please run php artisan laravelcrm:update first.');

            return 1;
        }

        if (config('laravel-crm.teams') && ! SharedRoles::enabled()) {
            $this->error('The CRM has teams on, but Spatie\'s teams are off (permission.teams) or your roles table has no team_id column. A role given now would count in every team.');

            return 1;
        }

        $email = $this->ask('Enter the user\'s email address');

        $user = $userClass::where('email', $email)->first();

        if ($user) {
            $this->info("User found: {$user->name} ({$user->email})");

            if (config('laravel-crm.teams') && ! $this->teamId($user)) {
                return $this->noTeam($user);
            }

            if (! $this->confirm('Grant this user CRM access?', true)) {
                $this->info('Aborted. No changes were made.');

                return 0;
            }

            $user->forceFill(['crm_access' => 1])->save();

            $this->info('CRM access granted.');
        } else {
            $this->info('No existing user found with that email. Creating a new user...');

            $firstname = $this->ask('First name');
            $lastname = $this->ask('Last name');
            $password = $this->secret('Password');

            if (! $password) {
                $this->error('A password is required.');

                return 1;
            }

            $user = $userClass::forceCreate([
                'name' => trim($firstname.' '.$lastname),
                'email' => $email,
                'password' => Hash::make($password),
                'crm_access' => 1,
            ]);

            $this->info("User created: {$user->name} ({$user->email})");
        }

        // A role counts in one team only. The one the user works in, because
        // that is the team whose records the CRM shows them.
        $teamId = null;

        if (config('laravel-crm.teams')) {
            if (! $teamId = $this->teamId($user)) {
                return $this->noTeam($user);
            }

            app(PermissionRegistrar::class)->setPermissionsTeamId($teamId);
            $user->unsetRelation('roles');
        }

        $roles = Role::crm()
            ->when(config('laravel-crm.teams'), fn ($query) => $query->visibleToTeam($teamId))
            ->pluck('name')
            ->unique()
            ->values()
            ->all();

        $selectedRole = $this->choice('Assign a CRM role', $roles, array_search('Employee', $roles) ?: 0);

        if ($existingCrmRole = $user->roles()->where('crm_role', 1)->first()) {
            $user->removeRole($existingCrmRole);
        }

        if ($role = Role::resolveForTeam($selectedRole, $teamId)) {
            $user->assignRole($role);
            $this->info("Role '{$selectedRole}' assigned.");
        }

        $this->info('✅ Done! The user now has CRM access.');

        return 0;
    }

    /**
     * The team the user works in. Read afresh: the host may give a new user a
     * team of their own.
     */
    protected function teamId(object $user): int|string|null
    {
        return $user->fresh()?->currentTeam?->id;
    }

    protected function noTeam(object $user): int
    {
        $this->error("{$user->email} has no current team, so no role was assigned. Teams are on, and a role counts in one team only.");
        $this->error('Add the user to a team in your application, then run this command again.');

        return 1;
    }
}
