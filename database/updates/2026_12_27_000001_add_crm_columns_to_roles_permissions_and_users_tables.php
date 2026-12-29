<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The CRM cannot work without these columns. They come from two published stubs,
 * add_fields_to_roles_permissions_tables and add_mailing_list_to_users_table,
 * whose names a host may have used for a migration of its own. When it has,
 * laravelcrm:update runs neither, so they are added here if they are missing.
 *
 * Both stubs check for the columns too, so either can still run afterwards.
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

        $this->addColumn($roles, 'description', fn (Blueprint $table) => $table->string('description')->nullable());
        $this->addColumn($roles, 'crm_role', fn (Blueprint $table) => $table->boolean('crm_role')->default(0));

        $this->addColumn($permissions, 'description', fn (Blueprint $table) => $table->string('description')->nullable());
        $this->addColumn($permissions, 'crm_permission', fn (Blueprint $table) => $table->boolean('crm_permission')->default(0));

        $this->addColumn('users', 'mailing_list', fn (Blueprint $table) => $table->boolean('mailing_list')->default(true));
    }

    /**
     * Reverse the migrations.
     *
     * Nothing to do: on almost every host the stubs added the columns, and
     * their own down() methods decide what happens to them.
     *
     * @return void
     */
    public function down()
    {
        //
    }

    private function addColumn(string $table, string $column, Closure $definition): void
    {
        if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
            Schema::table($table, $definition);
        }
    }
};
