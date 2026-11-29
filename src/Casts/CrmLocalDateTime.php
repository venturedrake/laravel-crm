<?php

namespace VentureDrake\LaravelCrm\Casts;

use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use VentureDrake\LaravelCrm\Support\CrmTimezone;

/**
 * A datetime column holding wall-clock time in the CRM timezone (see CrmTimezone).
 *
 * Reading gives a Carbon for the right instant, already set to the CRM zone, so
 * format() prints the stored wall time while diffForHumans() and comparisons with
 * now() are correct. Writing a datetime-local string stores it as typed; writing a
 * DateTimeInterface (or a string with an explicit offset) converts it to the CRM
 * zone first, so a UTC Carbon is never stored as if it were CRM wall time.
 */
class CrmLocalDateTime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        $timezone = CrmTimezone::name();

        if ($value instanceof DateTimeInterface) {
            return Date::instance($value)->setTimezone($timezone);
        }

        return Date::parse($value, $timezone)->setTimezone($timezone);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        $timezone = CrmTimezone::name();

        if ($value instanceof DateTimeInterface) {
            $date = Date::instance($value);
        } elseif (is_numeric($value)) {
            $date = Date::createFromTimestamp($value);
        } else {
            $date = Date::parse($value, $timezone);
        }

        return $date->setTimezone($timezone)->format($model->getDateFormat());
    }
}
