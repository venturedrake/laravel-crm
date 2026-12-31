<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spatie\Permission\Exceptions\RoleAlreadyExists;
use Spatie\Permission\PermissionRegistrar;
use Throwable;
use VentureDrake\LaravelCrm\Events\RoleReplaced;
use VentureDrake\LaravelCrm\Exceptions\RoleStillReferenced;

/**
 * With teams on, the default CRM roles are one shared row each (`team_id` is
 * null), and a team has a copy only of a role it has customised. Up to 2.7.9
 * every team had a copy of all of them.
 *
 * Only the query builder is used, never Spatie's models: loading those can load
 * every permission with every role of every team, which is what an install with
 * hundreds of teams has no memory for.
 */
class SharedRoles
{
    /**
     * With more copies to merge than this, laravelcrm:update stops and asks for
     * laravelcrm:consolidate-roles first. About 25 teams.
     */
    public const MAX_MERGEABLE = 100;

    /**
     * The column in which a team's copy keeps the id of the newest permission
     * that it has been offered. A permission that the copy lacks is one the
     * team took away if it is older than that, and one that never reached the
     * copy if it is newer.
     */
    public const SEEN = 'crm_permissions_seen';

    /**
     * Whether roles can belong to a team here: both kinds of teams are on, and
     * the columns exist.
     */
    public static function enabled(): bool
    {
        return config('laravel-crm.teams')
            && config('permission.teams')
            && CrmSchema::hasColumns(static::table('roles'), ['team_id', 'crm_role']);
    }

    /**
     * The shared CRM roles.
     *
     * @return Collection<int, object>
     */
    public static function all(): Collection
    {
        return DB::table(static::table('roles'))
            ->where('crm_role', 1)
            ->whereNull('team_id')
            ->orderBy('id')
            ->get(['id', 'name', 'guard_name']);
    }

    /**
     * The ids of the shared roles that a team has a copy of.
     *
     * @return list<int|string>
     */
    public static function customisedBy(int|string $teamId): array
    {
        return DB::table(static::table('roles').' as shared')
            ->join(static::table('roles').' as own', fn (JoinClause $join) => $join
                ->on('own.name', '=', 'shared.name')
                ->on('own.guard_name', '=', 'shared.guard_name')
                ->where('own.crm_role', 1)
                ->where('own.team_id', $teamId))
            ->where('shared.crm_role', 1)
            ->whereNull('shared.team_id')
            ->get(['shared.id', 'shared.name', 'own.name as own_name'])
            // MySQL also matches "employee" and "Employée", which are not copies.
            ->filter(fn (object $role) => $role->name === $role->own_name)
            ->pluck('id')
            ->all();
    }

    /**
     * The ids of the teams that have a CRM role of their own, a page at a time.
     *
     * @return \Generator<int, list<int|string>>
     */
    public static function teamPages(int $size = 100): \Generator
    {
        $last = null;

        do {
            $page = DB::table(static::table('roles'))
                ->where('crm_role', 1)
                ->whereNotNull('team_id')
                ->when($last !== null, fn ($query) => $query->where('team_id', '>', $last))
                ->distinct()
                ->orderBy('team_id')
                ->limit($size)
                ->pluck('team_id')
                ->all();

            if ($page !== []) {
                yield $page;
                $last = end($page);
            }
        } while (count($page) === $size);
    }

    /**
     * The teams' copies of the shared roles, each with whether it is still the
     * same: it has the same permissions, and no description of its own.
     *
     * Counted by the database, so that no links are loaded.
     *
     * @param  list<int|string>|null  $teamIds  null for every team
     * @param  bool  $crmOnly  compare with the shared role as it will be without
     *                         the application's own permissions
     * @return Collection<int, object> id, team_id, name, shared_id, links, own_description, identical
     */
    public static function copies(?array $teamIds = null, bool $crmOnly = false): Collection
    {
        $pivot = static::table('role_has_permissions');
        [$roleKey, $permissionKey] = static::pivotKeys();

        // Few queries on purpose. Only MySQL has an index of the links by role,
        // so each of these reads the whole table on the other databases.
        $expected = DB::table($pivot)
            ->whereIn($roleKey, static::all()->pluck('id'))
            ->when($crmOnly, fn ($query) => $query->whereIn($permissionKey, static::crmPermissions()))
            ->groupBy($roleKey)
            ->select($roleKey.' as id')
            ->selectRaw('count(*) as links')
            ->pluck('links', 'id');

        // Compared here and not by the database: MySQL takes "our managers" and
        // "Our managers" for the same. Most roles have none.
        $descriptions = DB::table(static::table('roles'))
            ->where('crm_role', 1)
            ->whereNotNull('description')
            ->when($teamIds !== null, fn ($query) => $query->where(fn ($query) => $query->whereNull('team_id')->orWhereIn('team_id', $teamIds)))
            ->pluck('description', 'id');

        return DB::table(static::table('roles').' as copies')
            ->join(static::table('roles').' as shared', fn (JoinClause $join) => $join
                ->on('shared.name', '=', 'copies.name')
                ->on('shared.guard_name', '=', 'copies.guard_name')
                ->where('shared.crm_role', 1)
                ->whereNull('shared.team_id'))
            ->leftJoin($pivot.' as held', 'held.'.$roleKey, '=', 'copies.id')
            ->leftJoin($pivot.' as common', fn (JoinClause $join) => $join
                ->on('common.'.$permissionKey, '=', 'held.'.$permissionKey)
                ->on('common.'.$roleKey, '=', 'shared.id')
                ->when($crmOnly, fn ($join) => $join->whereIn('common.'.$permissionKey, static::crmPermissions())))
            ->where('copies.crm_role', 1)
            ->whereNotNull('copies.team_id')
            ->when($teamIds !== null, fn ($query) => $query->whereIn('copies.team_id', $teamIds))
            ->groupBy('copies.id', 'copies.team_id', 'copies.name', 'shared.id', 'shared.name')
            ->orderBy('copies.id')
            ->select('copies.id', 'copies.team_id', 'copies.name', 'shared.id as shared_id', 'shared.name as shared_name')
            ->selectRaw('count('.static::wrap('held.'.$permissionKey).') as links')
            ->selectRaw('count('.static::wrap('common.'.$permissionKey).') as in_common')
            ->get()
            // MySQL also matches "owner", which no Owner check does.
            ->filter(fn (object $copy) => $copy->name === $copy->shared_name)
            ->map(fn (object $copy) => (object) [
                'id' => $copy->id,
                'team_id' => $copy->team_id,
                'name' => $copy->name,
                'shared_id' => $copy->shared_id,
                'links' => (int) $copy->links,
                'own_description' => $own = (string) ($descriptions[$copy->id] ?? '') !== (string) ($descriptions[$copy->shared_id] ?? ''),
                'identical' => ! $own
                    && (int) $copy->links === (int) $copy->in_common
                    && (int) $copy->links === (int) ($expected[$copy->shared_id] ?? 0),
            ])
            ->values();
    }

    /**
     * How many copies laravelcrm:consolidate-roles would merge.
     */
    public static function countMergeable(): int
    {
        return static::enabled() ? static::copies()->where('identical', true)->count() : 0;
    }

    /**
     * What a copy lacks and has extra, by name.
     *
     * @return array{lacks: list<string>, extra: list<string>}
     */
    public static function differences(object $copy, bool $crmOnly = false): array
    {
        [, $permissionKey] = static::pivotKeys();

        $names = fn (Builder $has, Builder $hasNot) => DB::table(static::table('permissions'))
            ->whereIn('id', $has->select($permissionKey))
            ->whereNotIn('id', $hasNot->select($permissionKey))
            ->orderBy('name')
            ->pluck('name')
            ->all();

        return [
            'lacks' => $names(static::links($copy->shared_id, $crmOnly), static::links($copy->id)),
            'extra' => $names(static::links($copy->id), static::links($copy->shared_id, $crmOnly)),
        ];
    }

    /**
     * The application's own permissions that the shared roles hold, and so give
     * to every team. Up to 2.7.9 each update granted Owner and Admin all of them.
     *
     * @return array<string, list<string>> permission names by role name
     */
    public static function applicationPermissions(): array
    {
        [$roleKey, $permissionKey] = static::pivotKeys();

        // There may be one of the same name for each guard.
        return static::all()->groupBy('name')->map(fn (Collection $roles) => DB::table(static::table('permissions'))
            ->whereIn('id', DB::table(static::table('role_has_permissions'))->whereIn($roleKey, $roles->pluck('id'))->select($permissionKey))
            ->whereNotIn('id', static::crmPermissions())
            ->orderBy('name')
            ->pluck('name')
            ->unique()
            ->values()
            ->all()
        )->filter()->all();
    }

    public static function removeApplicationPermissions(): int
    {
        [$roleKey, $permissionKey] = static::pivotKeys();

        return DB::table(static::table('role_has_permissions'))
            ->whereIn($roleKey, static::all()->pluck('id'))
            ->whereNotIn($permissionKey, static::crmPermissions())
            ->delete();
    }

    /**
     * Bring a team's copies up to date, where it has not changed their
     * permissions.
     *
     * A copy that lacks nothing but new permissions gets those. Without them it
     * would look customised from then on. Owner is not the team's to change, so
     * its copy always gets everything. Only CRM permissions are ever granted.
     *
     * New for a copy is what is newer than the last permission it was offered,
     * which is noted on the copy in the same transaction. So a team that fails,
     * or that a run never reaches, gets them on the next run, and no team gets
     * back what it took away after it had them.
     *
     * @param  list<int>  $new  permissions that the shared roles have only now been given
     * @return array<string, list<string>> the names granted, by role name
     */
    public static function bringUpToDate(int|string $teamId, array $new = []): array
    {
        [$roleKey, $permissionKey] = static::pivotKeys();
        $shared = static::all();
        $latest = static::latestPermission();

        return DB::transaction(function () use ($teamId, $new, $shared, $latest, $roleKey, $permissionKey) {
            $copies = DB::table(static::table('roles'))
                ->where(['team_id' => $teamId, 'crm_role' => 1])
                ->get(['id', 'name', 'guard_name', ...($latest === null ? [] : [static::SEEN])]);
            $crm = static::crmPermissions()->pluck('id')->all();
            // One query, for the same reason as in copies().
            $held = DB::table(static::table('role_has_permissions'))
                ->whereIn($roleKey, $copies->concat($shared)->pluck('id'))
                ->get([$roleKey.' as role', $permissionKey.' as permission'])
                ->groupBy('role')
                ->map(fn (Collection $links) => $links->pluck('permission')->all());
            $behind = [];

            foreach ($copies as $copy) {
                if (! $source = $shared->first(fn ($role) => $role->name === $copy->name && $role->guard_name === $copy->guard_name)) {
                    continue;
                }

                $missing = array_values(array_diff(array_intersect($held[$source->id] ?? [], $crm), $held[$copy->id] ?? []));
                $seen = $copy->{static::SEEN} ?? null;

                $behind[] = [
                    'id' => $copy->id,
                    'name' => $copy->name,
                    'missing' => $missing,
                    'unseen' => $seen === null ? [] : array_filter($missing, fn ($permission) => (int) $permission > (int) $seen),
                    'customised' => array_diff($held[$copy->id] ?? [], $held[$source->id] ?? []) !== [],
                ];
            }

            // An Owner role holds everything, so what the team's lacks was never
            // delivered. Up to 2.7.9 a failed copy left whole teams without the
            // permissions of a release, and only warned about it.
            $new = array_merge($new, ...array_column(array_filter($behind, fn ($copy) => $copy['name'] === 'Owner'), 'missing'));
            $granted = [];

            foreach ($behind as $copy) {
                if ($copy['missing'] === []
                    || ($copy['name'] !== 'Owner' && ($copy['customised'] || array_diff($copy['missing'], $new, $copy['unseen']) !== []))) {
                    continue;
                }

                DB::table(static::table('role_has_permissions'))->insert(array_map(
                    fn ($permission) => [$permissionKey => $permission, $roleKey => $copy['id']],
                    $copy['missing']
                ));

                $granted[$copy['name']] = DB::table(static::table('permissions'))->whereIn('id', $copy['missing'])->orderBy('name')->pluck('name')->all();
            }

            // Also a copy that was left alone: it has had its chance.
            if ($latest !== null && $behind !== []) {
                DB::table(static::table('roles'))
                    ->whereIn('id', array_column($behind, 'id'))
                    ->where(fn ($query) => $query->whereNull(static::SEEN)->orWhere(static::SEEN, '<', $latest))
                    ->update([static::SEEN => $latest]);
            }

            return $granted;
        });
    }

    /**
     * The id of the newest permission, which a copy notes when it has been
     * offered them all. Null where that cannot be kept: the migration that adds
     * the column has not run, or the ids are not numbers.
     */
    public static function latestPermission(): ?int
    {
        if (! CrmSchema::hasColumns(static::table('roles'), [static::SEEN])) {
            return null;
        }

        $latest = DB::table(static::table('permissions'))->max('id');

        return is_int($latest) || (is_string($latest) && ctype_digit($latest)) ? (int) $latest : null;
    }

    /**
     * Before new permissions are handed out. A copy with nothing noted was made
     * while the column did not exist: it has been offered every permission but
     * the new ones. Noted first, so that a team that fails is tried again.
     *
     * Only as far as the newest permission that is not new, so that nothing
     * older counts as never offered.
     *
     * @param  list<int>  $new
     */
    public static function startTracking(array $new): void
    {
        if (static::latestPermission() === null) {
            return;
        }

        $old = array_diff(static::crmPermissions()->pluck('id')->map(fn ($id) => (int) $id)->all(), $new);

        DB::table(static::table('roles'))
            ->where('crm_role', 1)
            ->whereNotNull('team_id')
            ->whereNull(static::SEEN)
            ->update([static::SEEN => $old === [] ? 0 : max($old)]);
    }

    /**
     * Keep others from changing a team's CRM roles until the transaction ends.
     */
    public static function lockTeam(int|string $teamId): void
    {
        DB::table(static::table('roles'))->where(['team_id' => $teamId, 'crm_role' => 1])->lockForUpdate()->pluck('id');
    }

    /**
     * Put the shared roles in the place of a team's own copies, and delete
     * those. Call it in a transaction.
     *
     * An assignment or invitation of another team that points at a copy has
     * never had any effect. It is dropped: moved to the shared role, it would
     * start to count in that team.
     *
     * @param  array<int|string, int|string>  $replacements  shared role ids by the copy's id
     * @param  list<array{0: string, 1: string, 2: list<list<string>>}>|null  $hostColumns  hostColumns(), when it is known already
     * @param  list<array{0: string, 1: string}>|null  $foreignKeys  foreignKeyColumns(), when it is known already
     *
     * @throws RoleStillReferenced when rows of the application would be lost with a copy
     */
    public static function replaceCopies(array $replacements, int|string $teamId, ?array $hostColumns = null, ?array $foreignKeys = null): void
    {
        [$roleKey] = static::pivotKeys();
        $hostColumns ??= static::hostColumns();
        $foreignKeys ??= static::foreignKeyColumns($hostColumns);
        $invitations = static::invitations();

        foreach ($replacements as $copyId => $sharedId) {
            static::moveAssignments($copyId, $sharedId, $teamId);

            $invitations?->clone()->where(['role_id' => $copyId, 'team_id' => $teamId])->update(['role_id' => $sharedId]);

            foreach ($hostColumns as $column) {
                static::moveHostRows($column[0], $column[1], $copyId, $sharedId, $column[2] ?? []);
            }

            RoleReplaced::dispatch($copyId, $sharedId, $teamId);
        }

        $copyIds = array_keys($replacements);

        // After the event, so that a listener can have moved them.
        foreach ($foreignKeys as [$table, $column]) {
            if ($rows = DB::table($table)->whereIn($column, $copyIds)->count()) {
                throw new RoleStillReferenced("{$rows} rows of \"{$table}.{$column}\" still refer to roles of this team that are to be deleted, and would be deleted or emptied with them. Add the column to \"role_id_columns\" in config/laravel-crm.php, or move the rows in a listener for ".RoleReplaced::class.'.');
            }
        }

        static::assignments()->whereIn($roleKey, $copyIds)->delete();
        $invitations?->clone()->whereIn('role_id', $copyIds)->update(['role_id' => null]);
        DB::table(static::table('role_has_permissions'))->whereIn($roleKey, $copyIds)->delete();
        DB::table(static::table('roles'))->whereIn('id', $copyIds)->delete();
    }

    /**
     * Give a team its own copy of a shared role, with the same permissions, and
     * move its users and open invitations to it. Call it in a transaction.
     *
     * @param  string|null  $name  when the copy is to have another name
     *
     * @throws RoleAlreadyExists when the team has a role of that name
     */
    public static function copyForTeam(object $shared, int|string $teamId, ?string $name = null): int
    {
        [$roleKey, $permissionKey] = static::pivotKeys();

        $latest = static::latestPermission();

        try {
            $copyId = DB::table(static::table('roles'))->insertGetId([
                'name' => $name ?? $shared->name,
                'guard_name' => $shared->guard_name,
                'description' => $shared->description,
                'crm_role' => 1,
                'team_id' => $teamId,
                'created_at' => now(),
                'updated_at' => now(),
                // It starts with all there is, so what it lacks later was taken away.
            ] + ($latest === null ? [] : [static::SEEN => $latest]));
        } catch (UniqueConstraintViolationException) {
            throw RoleAlreadyExists::create($name ?? $shared->name, $shared->guard_name);
        }

        DB::table(static::table('role_has_permissions'))->insert(
            static::links($shared->id)->pluck($permissionKey)
                ->map(fn ($permission) => [$permissionKey => $permission, $roleKey => $copyId])
                ->all()
        );

        static::moveToCopy($shared->id, $copyId, $teamId);

        return $copyId;
    }

    /**
     * Move a team's users and open invitations from a shared role to the team's
     * copy of it. Call it in a transaction.
     */
    public static function moveToCopy(int|string $sharedId, int|string $copyId, int|string $teamId): void
    {
        static::moveAssignments($sharedId, $copyId, $teamId);

        static::invitations()
            ?->where(['role_id' => $sharedId, 'team_id' => $teamId])
            ->whereNull('accepted_at')
            ->update(['role_id' => $copyId]);

        RoleReplaced::dispatch($sharedId, $copyId, $teamId);
    }

    /**
     * How many users hold a role in a team.
     */
    public static function countUsers(int|string $roleId, int|string $teamId): int
    {
        return static::assignments()->where([static::pivotKeys()[0] => $roleId, 'team_id' => $teamId])->count();
    }

    /**
     * Clear a role from every invitation, before it is deleted for good.
     */
    public static function clearInvitations(int|string $roleId): void
    {
        static::invitations()?->where('role_id', $roleId)->update(['role_id' => null]);
    }

    /**
     * How many assignments of these copies belong to the copy's own team, and
     * how many do not.
     *
     * @param  list<int|string>  $copyIds
     * @return array{moved: int, dropped: int}
     */
    public static function countAssignments(array $copyIds): array
    {
        $roleKey = static::pivotKeys()[0];
        $all = static::assignments()->whereIn($roleKey, $copyIds)->count();

        $own = DB::table(static::table('model_has_roles').' as assignments')
            ->join(static::table('roles').' as copies', 'copies.id', '=', 'assignments.'.$roleKey)
            ->whereIn('copies.id', $copyIds)
            ->whereColumn('assignments.team_id', 'copies.team_id')
            ->count();

        return ['moved' => $own, 'dropped' => $all - $own];
    }

    /**
     * The host's columns in `laravel-crm.role_id_columns`: the table, the column,
     * and for each unique key that the column is part of, its other columns.
     *
     * @return list<array{0: string, 1: string, 2: list<list<string>>}>
     *
     * @throws InvalidArgumentException when one of them does not exist, or is not the host's
     */
    public static function hostColumns(): array
    {
        return array_map(function ($entry) {
            $dot = is_string($entry) ? strrpos($entry, '.') : false;
            $column = $dot ? [substr($entry, 0, $dot), substr($entry, $dot + 1)] : null;

            if ($column === null || ! CrmSchema::hasColumns($column[0], [$column[1]])) {
                throw new InvalidArgumentException('laravel-crm.role_id_columns: there is no column "'.(is_string($entry) ? $entry : gettype($entry)).'". Write each one as "table.column".');
            }

            // Moved here as well, an assignment that one team's role has in another
            // team would start to count there.
            if (in_array($column[0], static::ownTables(), true)) {
                throw new InvalidArgumentException('laravel-crm.role_id_columns: the CRM changes "'.$entry.'" itself. List only tables of your own.');
            }

            try {
                $unique = array_filter(Schema::getIndexes($column[0]), fn (array $index) => $index['unique'] && in_array($column[1], $index['columns'], true));
            } catch (Throwable) {
                // A table that Schema does not find, such as one named with its database.
                $unique = [];
            }

            return [...$column, array_values(array_map(fn (array $index) => array_values(array_diff($index['columns'], [$column[1]])), $unique))];
        }, array_values((array) config('laravel-crm.role_id_columns')));
    }

    /**
     * The application's columns that a foreign key ties to the roles table, and
     * that are not among the listed ones. Deleting a role deletes their rows or
     * empties the column, depending on the key, or is refused by the database.
     *
     * @param  list<array{0: string, 1: string}>  $hostColumns
     * @return list<array{0: string, 1: string}>
     */
    public static function foreignKeyColumns(array $hostColumns): array
    {
        $prefix = DB::connection()->getTablePrefix();
        $listed = array_map(fn (array $column) => $column[0].'.'.$column[1], $hostColumns);
        // Schema gives names without the database that a host may have put in them.
        $own = array_map(fn (string $table) => Str::afterLast($table, '.'), static::ownTables());
        $columns = [];

        // Only this database. Since Laravel 12 the tables of every database on a
        // MySQL server are listed unless one is named.
        $schema = DB::connection()->getSchemaBuilder();
        $tables = $schema->getTables(method_exists($schema, 'getCurrentSchemaName') ? $schema->getCurrentSchemaName() : null);

        foreach ($tables as $table) {
            $name = $prefix !== '' && str_starts_with($table['name'], $prefix) ? substr($table['name'], strlen($prefix)) : $table['name'];

            if (in_array($name, $own, true)) {
                continue;
            }

            try {
                $keys = $schema->getForeignKeys($name);
            } catch (Throwable) {
                continue;
            }

            foreach ($keys as $key) {
                if ($key['foreign_table'] === $prefix.$own[0]
                    && $key['foreign_columns'] === ['id']
                    && count($key['columns']) === 1
                    && ! in_array($name.'.'.$key['columns'][0], $listed, true)) {
                    $columns[$name.'.'.$key['columns'][0]] = [$name, $key['columns'][0]];
                }
            }
        }

        return array_values($columns);
    }

    /**
     * Change a role id in a column of the host's. As text: the column may hold
     * names of roles as well, and MySQL would read those as the number 0.
     *
     * Where a unique key covers the column, a row that would become the same
     * as one of the new role is deleted instead. In a table without a team that
     * is the user of two teams whose copies are both merged.
     *
     * @param  list<list<string>>  $uniqueWith  the other columns of each such key
     */
    protected static function moveHostRows(string $table, string $column, int|string $fromId, int|string $toId, array $uniqueWith): void
    {
        $rows = fn ($roleId) => DB::table($table)->where($column, (string) $roleId);

        foreach ($uniqueWith as $others) {
            foreach ($rows($fromId)->get($others ?: [$column]) as $row) {
                $key = array_intersect_key((array) $row, array_flip($others));

                // The database counts rows with a null in the key as different.
                if (! in_array(null, $key, true) && $rows($toId)->where($key)->exists()) {
                    $rows($fromId)->where($key)->delete();
                }
            }
        }

        $rows($fromId)->update([$column => (string) $toId]);
    }

    /**
     * The tables with role ids that the CRM changes itself.
     *
     * @return list<string>
     */
    protected static function ownTables(): array
    {
        return [
            static::table('roles'),
            static::table('model_has_roles'),
            static::table('role_has_permissions'),
            config('laravel-crm.db_table_prefix').'user_invitations',
        ];
    }

    /**
     * Move a team's users from one role to another. Someone who holds both
     * keeps one.
     */
    protected static function moveAssignments(int|string $fromId, int|string $toId, int|string $teamId): void
    {
        $roleKey = static::pivotKeys()[0];
        $modelKey = config('permission.column_names.model_morph_key') ?: 'model_id';
        $of = fn ($roleId) => static::assignments()->where([$roleKey => $roleId, 'team_id' => $teamId]);

        $both = DB::table(static::table('model_has_roles').' as old')
            ->join(static::table('model_has_roles').' as new', fn (JoinClause $join) => $join
                ->on('new.team_id', '=', 'old.team_id')
                ->on('new.model_type', '=', 'old.model_type')
                ->on('new.'.$modelKey, '=', 'old.'.$modelKey))
            ->where(['old.'.$roleKey => $fromId, 'old.team_id' => $teamId, 'new.'.$roleKey => $toId])
            ->get(['old.model_type as type', 'old.'.$modelKey.' as id']);

        foreach ($both as $model) {
            $of($fromId)->where(['model_type' => $model->type, $modelKey => $model->id])->delete();
        }

        $of($fromId)->update([$roleKey => $toId]);
    }

    protected static function assignments(): Builder
    {
        return DB::table(static::table('model_has_roles'));
    }

    /**
     * Null before the release that added invitations has run its migrations.
     */
    protected static function invitations(): ?Builder
    {
        $table = config('laravel-crm.db_table_prefix').'user_invitations';

        return CrmSchema::hasTable($table) ? DB::table($table) : null;
    }

    protected static function links(int|string $roleId, bool $crmOnly = false): Builder
    {
        [$roleKey, $permissionKey] = static::pivotKeys();

        return DB::table(static::table('role_has_permissions'))
            ->where($roleKey, $roleId)
            ->when($crmOnly, fn ($query) => $query->whereIn($permissionKey, static::crmPermissions()));
    }

    protected static function crmPermissions(): Builder
    {
        return DB::table(static::table('permissions'))->where('crm_permission', 1)->select('id');
    }

    /**
     * Spatie lets the host rename both columns.
     *
     * @return array{0: string, 1: string}
     */
    protected static function pivotKeys(): array
    {
        $registrar = app(PermissionRegistrar::class);

        return [$registrar->pivotRole, $registrar->pivotPermission];
    }

    protected static function table(string $name): string
    {
        return config('permission.table_names.'.$name) ?: $name;
    }

    protected static function wrap(string $column): string
    {
        return DB::connection()->getQueryGrammar()->wrap($column);
    }
}
