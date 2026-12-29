<?php

namespace VentureDrake\LaravelCrm\Console\Concerns;

use Illuminate\Console\Command;
use VentureDrake\LaravelCrm\Observers\TeamObserver;
use VentureDrake\LaravelCrm\Support\HostTeams;

/**
 * @mixin Command
 */
trait SeedsTeamLookups
{
    /**
     * Copy the global rows of one CRM lookup table to every team that has none.
     */
    protected function seedTeamLookups(string $table, string $label): int
    {
        if (! config('laravel-crm.teams')) {
            $this->info("Teams are not enabled — skipping team {$label}.");

            return self::SUCCESS;
        }

        $teams = HostTeams::query();

        if ($teams === null) {
            $this->error(HostTeams::NOT_FOUND);

            return self::FAILURE;
        }

        foreach ($teams->get() as $team) {
            $count = TeamObserver::seedTeamLookup($table, $team->getKey());
            $name = HostTeams::label($team);

            $this->info($count > 0
                ? "Inserted {$count} {$label} for team {$name}"
                : "Team {$name} already has {$label}");
        }

        return self::SUCCESS;
    }
}
