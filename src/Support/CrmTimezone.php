<?php

namespace VentureDrake\LaravelCrm\Support;

use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The CRM's own clock.
 *
 * Scheduled activity times (task start/due, call/meeting/lunch start) come from
 * datetime-local inputs that carry no offset, so they are stored as wall-clock time
 * in this zone rather than in the app timezone. Anything that compares one of those
 * columns with "now" has to do it on this clock -- use wallClock() for the binding.
 */
class CrmTimezone
{
    /**
     * The CRM timezone: the `timezone` setting, then config('laravel-crm.timezone'),
     * then UTC. An identifier PHP does not recognise falls through to the next one.
     */
    public static function name(): string
    {
        try {
            $setting = app('laravel-crm.settings')->get('timezone');
        } catch (Throwable) {
            // No settings table yet (fresh install, early console boot).
            $setting = null;
        }

        foreach ([$setting, config('laravel-crm.timezone')] as $candidate) {
            if (is_string($candidate) && self::isValid($candidate)) {
                return $candidate;
            }
        }

        return 'UTC';
    }

    public static function now(): Carbon
    {
        return Carbon::now(self::name());
    }

    /**
     * The given instant as CRM wall-clock time, for comparing against a stored
     * scheduled time in a query.
     */
    public static function wallClock(DateTimeInterface $at, string $format = 'Y-m-d H:i:s'): string
    {
        return Carbon::instance($at)->setTimezone(self::name())->format($format);
    }

    /**
     * A system timestamp (created_at etc., stored in the app timezone) shown on the
     * CRM clock in the configured date and time formats.
     */
    public static function formatDateTime(DateTimeInterface $at): string
    {
        return Carbon::instance($at)
            ->setTimezone(self::name())
            ->format(self::dateFormat().' '.self::timeFormat());
    }

    /**
     * The `date_format` setting, then config('laravel-crm.date_format'), then Y-m-d.
     */
    public static function dateFormat(): string
    {
        return self::format('date_format', 'Y-m-d');
    }

    /**
     * The `time_format` setting, then config('laravel-crm.time_format'), then g:i A.
     */
    public static function timeFormat(): string
    {
        return self::format('time_format', 'g:i A');
    }

    private static function format(string $name, string $default): string
    {
        try {
            $setting = app('laravel-crm.settings')->get($name);
        } catch (Throwable) {
            $setting = null;
        }

        foreach ([$setting, config('laravel-crm.'.$name)] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return $default;
    }

    private static function isValid(string $timezone): bool
    {
        if ($timezone === '') {
            return false;
        }

        try {
            new DateTimeZone($timezone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
