<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schema::hasTable() and Schema::hasColumns() that also find a table named as
 * `database.table`, which a host may do for Spatie's tables or the CRM's
 * prefix. Laravel 11 looks for a table of that whole name in the current
 * database on MySQL, and so answers no for a table that every query reaches.
 */
class CrmSchema
{
    public static function hasTable(string $table): bool
    {
        return Schema::hasTable($table) || static::firstRow($table) !== false;
    }

    /**
     * @param  list<string>  $columns
     */
    public static function hasColumns(string $table, array $columns): bool
    {
        if (Schema::hasColumns($table, $columns)) {
            return true;
        }

        // A table without rows cannot tell, and has nothing to read or copy.
        $row = static::firstRow($table);

        return is_object($row) && array_diff($columns, array_keys((array) $row)) === [];
    }

    /**
     * The first row of a table that Schema may have missed, null when it has
     * none, and false when there is no such table.
     *
     * Read rather than asked for by column, because a query that fails spoils
     * a PostgreSQL transaction, and a team may be created inside one. There
     * Schema already understands `schema.table`, and is not second-guessed.
     */
    protected static function firstRow(string $table): object|false|null
    {
        if (! str_contains($table, '.') || DB::connection()->getDriverName() === 'pgsql') {
            return false;
        }

        try {
            return DB::table($table)->first();
        } catch (QueryException) {
            return false;
        }
    }
}
