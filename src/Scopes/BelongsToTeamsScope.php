<?php

namespace VentureDrake\LaravelCrm\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\Setting;

class BelongsToTeamsScope implements Scope
{
    /**
     * All of the extensions to be added to the builder.
     *
     * @var string[]
     */
    protected $extensions = ['AllTeams'];

    /**
     * The signed-URL document routes, where the signature is the authorisation
     * and the document carries its own team.
     */
    protected const SIGNED_DOCUMENT_ROUTES = [
        'laravel-crm.portal.invoices.*',
        'laravel-crm.portal.quotes.*',
        'laravel-crm.portal.purchase-orders.*',
    ];

    /**
     * Whether this scope constrains queries on the current request at all.
     *
     * Nova serves its own tenancy, so team scoping stands down there and every
     * query returns all teams' rows. Anything caching the result of a scoped
     * query has to partition itself on the same answer — see
     * SettingService::cacheKey() — so the condition lives here rather than
     * being restated at each call site where the two could drift apart.
     *
     * The signed document routes stand down for a different reason: those
     * links are authorised by their signature, and the recipient is a customer
     * with no account at all. Leaving the scope on meant a staff member who
     * happened to be signed in to team A got a 404 on team B's valid link,
     * because the route-model binding filtered the record out. Who is logged in
     * should not decide whether a signed link opens. Narrowed to these route
     * names rather than the whole `/p` prefix — the public feature board drops
     * global scopes and filters on PortalTeam itself, so it neither needs nor
     * wants this. Safe only because SettingService::forTeam() pins the settings
     * map to the document's team first; without that ordering, standing the
     * scope down here would widen the very leak it is paired with.
     */
    public static function appliesToRequest(): bool
    {
        if (self::signedDocumentRequest()) {
            return false;
        }

        return ! config('nova.path')
            || ! Str::startsWith(request()->getRequestUri(), config('nova.path'));
    }

    /**
     * Is this request one of the signed document routes?
     *
     * Separate from appliesToRequest() because SettingService has to tell the
     * two stand-down reasons apart when it partitions its cache.
     */
    public static function signedDocumentRequest(): bool
    {
        return request()->routeIs(...self::SIGNED_DOCUMENT_ROUTES);
    }

    public function apply(Builder $builder, Model $model)
    {
        if (config('laravel-crm.teams') && auth()->hasUser() && auth()->user()->currentTeam) {
            if (self::appliesToRequest()) {
                $this->extend($builder);

                if (in_array($model->getTable(), config('laravel-crm.model_with_global'))) {
                    $builder->where(function ($query) use ($model) {
                        $query->orWhere($model->getTable().'.team_id', auth()->user()->currentTeam->id)
                            ->orWhere($model->getTable().'.global', 1);
                    });
                } else {
                    $builder->where($model->getTable().'.team_id', auth()->user()->currentTeam->id);
                }
            }
        } elseif (auth()->hasUser() && self::hidesEveryTeam(auth()->user()) && self::appliesToRequest()) {
            $this->extend($builder);
            $this->applyWithoutTeam($builder, $model);
        }
    }

    /**
     * Whether this user can open the CRM but has no team, and so may see no
     * team's records: one whose team was deleted, or who was removed from it.
     *
     * Only for users with CRM access, as HasCrmAccess decides it. Anyone else
     * signed in to the host app never gets to a CRM page, but does use the
     * public portal and accept invitations, where the scope has always stood
     * down for them. On the portal it does so for CRM users with no team too:
     * a guest can open the same pages.
     */
    public static function hidesEveryTeam($user): bool
    {
        if (! config('laravel-crm.teams') || ! $user || $user->currentTeam || request()->routeIs('laravel-crm.portal.*')) {
            return false;
        }

        $owner = config('laravel-crm.crm_owner');

        return ($user->crm_access ?? null) == 1 || ($owner && $owner == ($user->email ?? null));
    }

    /**
     * Settings that belong to no team stay readable: they are the install's
     * own, or this user's, such as an alert they dismissed. Any other record
     * without a team is hidden too: it dates from before teams were turned on,
     * and is somebody's.
     */
    protected function applyWithoutTeam(Builder $builder, Model $model): void
    {
        $table = $model->getTable();

        if ($model instanceof Setting) {
            $builder->where(fn ($query) => $query->whereNull($table.'.team_id')->orWhere($table.'.global', 1));
        } elseif (in_array($table, config('laravel-crm.model_with_global'))) {
            $builder->where($table.'.global', 1);
        } else {
            $builder->whereRaw('1 = 0');
        }
    }

    /**
     * Extend the query builder with the needed functions.
     *
     * @return void
     */
    public function extend(Builder $builder)
    {
        foreach ($this->extensions as $extension) {
            $this->{"add{$extension}"}($builder);
        }
    }

    protected function addAllTeams(Builder $builder)
    {
        $builder->macro('allTeams', function (Builder $builder) {
            return $builder->withoutGlobalScope($this);
        });
    }
}
