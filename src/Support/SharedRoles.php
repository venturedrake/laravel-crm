<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;
use VentureDrake\LaravelCrm\Events\RoleReplaced;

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
     * The teams' copies of the shared roles, each with whether it still has the
     * same permissions.
     *
     * Counted by the database, so that no links are loaded.
     *
     * @param  list<int|string>|null  $teamIds  null for every team
     * @param  bool  $crmOnly  compare with the shared role as it will be without
     *                         the application's own permissions
     * @return Collection<int, object> id, team_id, name, shared_id, links, identical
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
                'identical' => (int) $copy->links === (int) $copy->in_common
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
        [, $permissionKey] = static::pivotKeys();

        return static::all()->mapWithKeys(fn (object $role) => [
            $role->name => DB::table(static::table('permissions'))
                ->whereIn('id', static::links($role->id)->select($permissionKey))
                ->whereNotIn('id', static::crmPermissions())
                ->orderBy('name')
                ->pluck('name')
                ->all(),
        ])->filter()->all();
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
     * Bring a team's copies up to date that an earlier release made, and that
     * it has not customised.
     *
     * A copy that lacks nothing but new permissions gets those. Without them it
     * would look customised from then on. Owner is not the team's to change, so
     * its copy always gets everything. Only CRM permissions are ever granted.
     *
     * @param  list<int>  $new  permissions that the shared roles have only now been given
     * @return array<string, list<string>> the names granted, by role name
     */
    public static function bringUpToDate(int|string $teamId, array $new = []): array
    {
        [$roleKey, $permissionKey] = static::pivotKeys();
        $shared = static::all();

        return DB::transaction(function () use ($teamId, $new, $shared, $roleKey, $permissionKey) {
            $copies = DB::table(static::table('roles'))->where(['team_id' => $teamId, 'crm_role' => 1])->get(['id', 'name', 'guard_name']);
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

                $behind[] = [
                    'id' => $copy->id,
                    'name' => $copy->name,
                    'missing' => array_values(array_diff(array_intersect($held[$source->id] ?? [], $crm), $held[$copy->id] ?? [])),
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
                    || ($copy['name'] !== 'Owner' && ($copy['customised'] || array_diff($copy['missing'], $new) !== []))) {
                    continue;
                }

                DB::table(static::table('role_has_permissions'))->insert(array_map(
                    fn ($permission) => [$permissionKey => $permission, $roleKey => $copy['id']],
                    $copy['missing']
                ));

                $granted[$copy['name']] = DB::table(static::table('permissions'))->whereIn('id', $copy['missing'])->orderBy('name')->pluck('name')->all();
            }

            return $granted;
        });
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
     * @param  list<array{0: string, 1: string}>|null  $hostColumns  hostColumns(), when it is known already
     */
    public static function replaceCopies(array $replacements, int|string $teamId, ?array $hostColumns = null): void
    {
        [$roleKey] = static::pivotKeys();
        $hostColumns ??= static::hostColumns();
        $invitations = static::invitations();

        foreach ($replacements as $copyId => $sharedId) {
            static::moveAssignments($copyId, $sharedId, $teamId);

            $invitations?->clone()->where(['role_id' => $copyId, 'team_id' => $teamId])->update(['role_id' => $sharedId]);

            foreach ($hostColumns as [$table, $column]) {
                // As text: the column may hold names of roles as well, and MySQL
                // would read those as the number 0.
                DB::table($table)->where($column, (string) $copyId)->update([$column => (string) $sharedId]);
            }

            RoleReplaced::dispatch($copyId, $sharedId, $teamId);
        }

        $copyIds = array_keys($replacements);

        static::assignments()->whereIn($roleKey, $copyIds)->delete();
        $invitations?->clone()->whereIn('role_id', $copyIds)->update(['role_id' => null]);
        DB::table(static::table('role_has_permissions'))->whereIn($roleKey, $copyIds)->delete();
        DB::table(static::table('roles'))->whereIn('id', $copyIds)->delete();
    }

    /**
     * Give a team its own copy of a shared role, with the same permissions, and
     * move its users and open invitations to it. Call it in a transaction.
     */
    public static function copyForTeam(object $shared, int|string $teamId): int
    {
        [$roleKey, $permissionKey] = static::pivotKeys();

        $copyId = DB::table(static::table('roles'))->insertGetId([
            'name' => $shared->name,
            'guard_name' => $shared->guard_name,
            'description' => $shared->description,
            'crm_role' => 1,
            'team_id' => $teamId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table(static::table('role_has_permissions'))->insert(
            static::links($shared->id)->pluck($permissionKey)
                ->map(fn ($permission) => [$permissionKey => $permission, $roleKey => $copyId])
                ->all()
        );

        static::moveAssignments($shared->id, $copyId, $teamId);

        static::invitations()
            ?->where(['role_id' => $shared->id, 'team_id' => $teamId])
            ->whereNull('accepted_at')
            ->update(['role_id' => $copyId]);

        RoleReplaced::dispatch($shared->id, $copyId, $teamId);

        return $copyId;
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
     * The host's columns in `laravel-crm.role_id_columns`, as table and column.
     *
     * @return list<array{0: string, 1: string}>
     *
     * @throws InvalidArgumentException when one of them does not exist
     */
    public static function hostColumns(): array
    {
        return array_map(function ($entry) {
            $dot = is_string($entry) ? strrpos($entry, '.') : false;
            $column = $dot ? [substr($entry, 0, $dot), substr($entry, $dot + 1)] : null;

            if ($column === null || ! CrmSchema::hasColumns($column[0], [$column[1]])) {
                throw new InvalidArgumentException('laravel-crm.role_id_columns: there is no column "'.(is_string($entry) ? $entry : gettype($entry)).'". Write each one as "table.column".');
            }

            return $column;
        }, array_values((array) config('laravel-crm.role_id_columns')));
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
