<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * With teams on, a team's own copy of a default role notes the id of the newest
 * permission it has been offered. laravelcrm:permissions gives a copy only what
 * is newer than that, so a team that it could not reach gets a release's
 * permissions on the next run, and a team that took one away does not get it
 * back.
 *
 * The copies that exist have been offered every permission there is now. This
 * runs before the seeder creates the ones of this release.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        $roles = config('permission.table_names.roles', 'roles');
        $permissions = config('permission.table_names.permissions', 'permissions');

        if (! Schema::hasTable($roles) || Schema::hasColumn($roles, 'crm_permissions_seen')) {
            return;
        }

        Schema::table($roles, fn (Blueprint $table) => $table->unsignedBigInteger('crm_permissions_seen')->nullable());

        // Without Spatie's teams there are no copies.
        if (! Schema::hasColumns($roles, ['team_id', 'crm_role']) || ! Schema::hasTable($permissions)) {
            return;
        }

        $latest = DB::table($permissions)->max('id');

        // Ids that are not numbers have no newest one, and nothing is noted.
        if (is_int($latest) || (is_string($latest) && ctype_digit($latest))) {
            DB::table($roles)->where('crm_role', 1)->whereNotNull('team_id')->update(['crm_permissions_seen' => $latest]);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        $roles = config('permission.table_names.roles', 'roles');

        if (Schema::hasTable($roles) && Schema::hasColumn($roles, 'crm_permissions_seen')) {
            Schema::table($roles, fn (Blueprint $table) => $table->dropColumn('crm_permissions_seen'));
        }
    }
};
