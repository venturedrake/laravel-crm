<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionClass;
use Throwable;
use VentureDrake\LaravelCrm\Observers\TeamObserver;

/**
 * The host application's own teams (Jetstream, Spark or home-made), as opposed
 * to the CRM's `crm_teams`.
 */
class HostTeams
{
    /**
     * Shown when teams are on but model() finds nothing.
     */
    public const NOT_FOUND = 'Teams are enabled but no Team model was found. Set LARAVEL_CRM_HOST_TEAM_MODEL to your application\'s Team model.';

    /**
     * The host's Team model: the configured one, then the one the user model's
     * currentTeam() relation points at, then its ownedTeams() relation, then
     * the two Laravel defaults.
     *
     * currentTeam() comes before ownedTeams() because it is the one the CRM
     * goes by: BelongsToTeamsScope shows a user the records of currentTeam. A
     * user model may keep the two apart, such as an ownedTeams() of
     * memberships, and the id of a membership is not the id of a tenant.
     *
     * @return class-string|null
     */
    public static function model(?object $user = null): ?string
    {
        $configured = config('laravel-crm.host_team_model');

        // One that cannot be a team counts as not set, as one that does not
        // exist does. Laravel\Jetstream\Team is abstract, for one.
        if ($configured && is_subclass_of($configured, Model::class) && ! (new ReflectionClass($configured))->isAbstract()) {
            return $configured;
        }

        // Jetstream's currentTeam() gives a saved user without a team one, so
        // it is asked of a new user and never of the one who is signed in.
        $blank = static::blankUser($user !== null ? $user::class : config('auth.providers.users.model'));

        return static::relatedTo($blank, 'currentTeam')
            ?? static::relatedTo($user ?? $blank, 'ownedTeams')
            ?? static::defaultModel();
    }

    protected static function blankUser(?string $class): ?object
    {
        try {
            return $class && class_exists($class) ? new $class : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The model that a relation of the user model points at.
     *
     * @return class-string|null
     */
    protected static function relatedTo(?object $user, string $method): ?string
    {
        try {
            if ($user === null || ! method_exists($user, $method)) {
                return null;
            }

            $relation = $user->{$method}();

            // A home-made one may return a collection or a query. A MorphTo
            // names the user model itself until it is loaded.
            if ($relation instanceof Relation && ! $relation instanceof MorphTo) {
                return get_class($relation->getRelated());
            }
        } catch (Throwable) {
            // Or need more than the blank user it is called on here. That is no
            // reason to stop an update, or whatever has just created a model.
        }

        return null;
    }

    /**
     * A query for every team, or null when there is no Team model.
     *
     * Without the model's global scopes and eager loads. A console command has
     * no signed-in user for a scope to go by, a deleted team may be restored,
     * and any of them may need a column or table from a migration of the host's
     * that has not run yet: laravelcrm:update comes before `migrate`.
     */
    public static function query(): ?Builder
    {
        $model = static::model();

        return $model === null ? null : (new $model)->newModelQuery();
    }

    /**
     * Why the host's teams cannot be read, or null when they can. Check it
     * before backfill().
     *
     * No reason for a command to fail: the table may be waiting for a migration
     * of the host's, and a deploy that stops here never gets to run it.
     */
    public static function problem(): ?string
    {
        try {
            $teams = static::query();
            $teams?->exists();
        } catch (QueryException $e) {
            return 'Your teams could not be read. If you have migrations pending, run "php artisan migrate". '.$e->getMessage();
        }

        return $teams === null ? static::NOT_FOUND : null;
    }

    /**
     * Whether a model that has just been created is one of the CRM's teams.
     *
     * The service provider observes App\Models\Team whatever it is. In an app
     * whose tenants are another model it may be anything, such as a sports team,
     * and its id is then the id of a tenant it has nothing to do with.
     *
     * @param  class-string|null  $model  the Team model, when it is known already
     */
    public static function isTeam(Model $created, ?string $model = null): bool
    {
        $model ??= static::model();

        if ($model === null || $created instanceof $model) {
            return true;
        }

        // Without the database, which one model may name and another not.
        $table = fn (Model $team) => Str::afterLast($team->getTable(), '.');

        return $table(new $model) === $table($created);
    }

    /**
     * A team's name for a message, as it is stored.
     *
     * Not through the model. An accessor may need an owner that is gone, and a
     * cast may give an array or fail to decrypt, and one such team would keep
     * the command from reaching all the others.
     */
    public static function label(Model $team): string
    {
        $name = $team->getAttributes()['name'] ?? null;

        return is_scalar($name) ? (string) $name : '#'.$team->getKey();
    }

    /**
     * Give every existing team its CRM lookup data and pipelines, and move its
     * records onto its own pipeline stages. Safe to repeat.
     *
     * Returns false, having done nothing, when there is no Team model.
     */
    public static function backfill(?callable $beforeEach = null): bool
    {
        $teams = static::query();

        if ($teams === null) {
            return false;
        }

        foreach ($teams->get() as $team) {
            if ($beforeEach !== null) {
                $beforeEach($team);
            }

            TeamObserver::seedCrmDataForTeam($team->getKey());
            TeamObserver::repointCrmRecordsToTeamPipelines($team->getKey());
        }

        return true;
    }

    /**
     * Whether any team lacks a pipeline for a kind of record that has a global
     * one. Deleted pipelines count, as they do in TeamObserver.
     *
     * One pipeline is not enough to go by. A hook of the host's may have added
     * it, or a team's creation may have been cut off part-way, and creating a
     * record of a kind without a pipeline fails.
     *
     * Until 2.7.9 only App\Models\Team and App\Team were looked for, and
     * db_update_1201 was set even when neither existed. Teams of any other
     * model were not seeded when they were created either.
     */
    public static function hasUnseededTeams(): bool
    {
        $teams = static::query();

        if ($teams === null) {
            return false;
        }

        $pipelines = DB::table(config('laravel-crm.db_table_prefix').'pipelines')
            ->distinct()
            ->get(['team_id', 'model']);

        $global = $pipelines->whereNull('team_id')->pluck('model');
        $byTeam = $pipelines->whereNotNull('team_id')->groupBy('team_id')->map->pluck('model');

        return $teams->get()->contains(
            fn (Model $team) => ! isset($byTeam[$team->getKey()]) || $global->diff($byTeam[$team->getKey()])->isNotEmpty()
        );
    }

    /**
     * Seed new teams of a Team model that is neither App\Models\Team nor
     * App\Team. The service provider observes those two itself.
     *
     * Listens to every model rather than calling $model::observe(), which boots
     * the model. That would be before the session has started, and a model that
     * adds a global scope only for a signed-in user (`if (auth()->check())` in
     * booted()) would go without it for the whole request, and show every
     * tenant's teams. For the same reason the model is not looked up until
     * something has been created.
     */
    public static function observeCustomModel(): void
    {
        if (! config('laravel-crm.teams')) {
            return;
        }

        $known = [];

        app('events')->listen('eloquent.created: *', function (string $event, array $payload) use (&$known) {
            $created = $payload[0] ?? null;

            if (! $created instanceof Model) {
                return;
            }

            if ($known[$created::class] ??= static::isCustomModel($created::class)) {
                app(TeamObserver::class)->created($created);
            }
        });
    }

    /**
     * Whether a class is the host's Team model, and not one of the two that the
     * service provider observes.
     */
    protected static function isCustomModel(string $class): bool
    {
        // Neither can be a team, and looking up the model boots it.
        if (str_starts_with($class, 'VentureDrake\\LaravelCrm\\Models\\') || static::isSameClass($class, config('auth.providers.users.model'))) {
            return false;
        }

        return ! static::isSameClass($class, static::defaultModel()) && static::isSameClass($class, static::model());
    }

    /**
     * Compared by class rather than by name: the service provider makes
     * App\Team an alias of App\Models\Team.
     */
    protected static function isSameClass(string $class, ?string $other): bool
    {
        return $other !== null && class_exists($other) && (new ReflectionClass($other))->getName() === $class;
    }

    /**
     * @return class-string|null
     */
    protected static function defaultModel(): ?string
    {
        foreach (['App\Models\Team', 'App\Team'] as $class) {
            if (class_exists($class)) {
                return $class;
            }
        }

        return null;
    }
}
