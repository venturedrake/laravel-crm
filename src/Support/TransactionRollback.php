<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Run a callback if the open transaction is rolled back - including by an
 * outer transaction after this one committed into it.
 *
 * Recent Laravel releases have this built in as DB::afterRollBack() (13.42
 * does). The package also supports Laravel 11 and 12 releases that may not,
 * so there it is done here off the TransactionRolledBack and
 * TransactionCommitted events: a callback is held against the transaction
 * level it was registered at, runs when a rollback takes the connection below
 * that level, moves down a level when its transaction commits into an outer
 * one, and is dropped once the outermost transaction commits.
 *
 * The fallback misses one case the built-in hook covers: the database
 * refusing the final COMMIT itself, which fires no rolled-back event.
 */
class TransactionRollback
{
    /** @var array<string, array<int, array<int, callable>>> connection => level => callbacks */
    protected static array $pending = [];

    /** The event dispatcher the fallback listeners are registered on. */
    protected static ?int $listeningOn = null;

    protected static bool $forceFallback = false;

    /**
     * Run $callback if the current transaction on $connection rolls back.
     * Outside a transaction there is nothing to roll back, and it is dropped.
     */
    public static function onRollback(callable $callback, ?string $connection = null): void
    {
        $db = DB::connection($connection);

        if (! static::$forceFallback && method_exists($db, 'afterRollBack')) {
            $db->afterRollBack($callback);

            return;
        }

        $level = $db->transactionLevel();

        if ($level < 1) {
            return;
        }

        static::listen();

        static::$pending[$db->getName()][$level][] = $callback;
    }

    /**
     * Use the event-driven fallback even where DB::afterRollBack() exists,
     * so the test suite can cover the path Laravel 11 takes.
     *
     * @internal
     */
    public static function forceFallback(bool $force = true): void
    {
        static::$forceFallback = $force;
        static::$pending = [];
    }

    protected static function listen(): void
    {
        $events = app('events');

        if (static::$listeningOn === spl_object_id($events)) {
            return;
        }

        static::$listeningOn = spl_object_id($events);
        static::$pending = [];

        Event::listen(TransactionRolledBack::class, fn (TransactionRolledBack $event) => static::rolledBack($event->connection));
        Event::listen(TransactionCommitted::class, fn (TransactionCommitted $event) => static::committed($event->connection));
    }

    protected static function rolledBack(ConnectionInterface $connection): void
    {
        $name = $connection->getName();
        $level = $connection->transactionLevel();

        $levels = static::$pending[$name] ?? [];
        krsort($levels);

        foreach ($levels as $pendingLevel => $callbacks) {
            if ($pendingLevel <= $level) {
                continue;
            }

            unset(static::$pending[$name][$pendingLevel]);

            foreach ($callbacks as $callback) {
                $callback();
            }
        }
    }

    protected static function committed(ConnectionInterface $connection): void
    {
        $name = $connection->getName();
        $level = $connection->transactionLevel();

        foreach (static::$pending[$name] ?? [] as $pendingLevel => $callbacks) {
            if ($pendingLevel <= $level) {
                continue;
            }

            unset(static::$pending[$name][$pendingLevel]);

            // Committed into an outer transaction: its rollback still undoes
            // this one. Committed for good: nothing left to undo.
            if ($level > 0) {
                static::$pending[$name][$level] = array_merge(static::$pending[$name][$level] ?? [], $callbacks);
            }
        }
    }
}
