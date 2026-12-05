<?php

namespace VentureDrake\LaravelCrm\Support;

/**
 * The value a user select posts back.
 *
 * usersOptions() offers "Unallocated" as a real choice with the sentinel id 0, because a
 * select cannot round-trip null. Nothing may store that sentinel: the user columns are
 * foreign keys to users.id, so 0 has to become null before it reaches the database.
 */
class UserOption
{
    public const UNALLOCATED = 0;

    /**
     * The user ID to store: null for "Unallocated" or an empty value, otherwise the ID.
     */
    public static function id(mixed $value): ?int
    {
        if ($value === null || $value === '' || (string) $value === (string) self::UNALLOCATED) {
            return null;
        }

        return (int) $value;
    }

    /**
     * Validation rules for a user select. "Unallocated" passes; any other value must be a
     * real user, so an unknown ID fails validation instead of tripping the foreign key.
     */
    public static function rules(mixed $value): array
    {
        return array_filter([
            'nullable',
            'integer',
            self::id($value) !== null ? 'exists:users,id' : null,
        ]);
    }
}
