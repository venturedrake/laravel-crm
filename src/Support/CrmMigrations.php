<?php

namespace VentureDrake\LaravelCrm\Support;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use PhpToken;
use RuntimeException;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;

/**
 * Which migrations belong to this package, which of them have run, and which
 * published copies still match the stub they came from.
 *
 * The package delivers migrations two ways: real .php files in
 * database/updates, and a frozen set of stubs published into the host's
 * database/migrations. The host's own migrations live in that same directory,
 * so everything here is matched against the stub set by name.
 *
 * Names are compared without the timestamp, because hosts published the same
 * stub under different timestamps over the years. Releases 0.2.4 to 0.6.2 could
 * write one with a single-digit second, such as 2021_05_04_10151_, so the time
 * is five or six digits. Release 0.2.3 put a number after it, as in
 * 2021_04_23_100300_2_create_laravel_crm_settings_table.
 */
class CrmMigrations
{
    protected const TIMESTAMP = '/^(\d{4}_\d{2}_\d{2}_)(\d{5,6})_(?:\d+_)?/';

    /**
     * Stubs published under a name other than their own.
     *
     * @var array<string, string>
     */
    protected const PUBLISHED_AS = [
        'add_location_to_laravel_crm_activities_tables' => 'add_location_to_laravel_crm_activities_table',
    ];

    public function __construct(protected Filesystem $files) {}

    /**
     * Sort every stub, and every host file named after one, by what
     * laravelcrm:update should do with it.
     *
     * - missing:    name => stub, never run here and not published
     * - outdated:   file => stub, CRM file that has not run and differs from its stub
     * - pending:    files to run, outdated ones included
     * - changed:    files that have run and differ from their stub
     * - held:       files that have not run, differ from the stub, and carry a
     *               name so generic that they may be the host's own
     * - duplicates: files that have not run, but whose migration has, under
     *               another timestamp or name, from a file that is still there
     * - orphans:    the same, but the file that ran is gone, so that a new
     *               database has only this one to run
     *
     * @return array{missing: array<string, string>, outdated: array<string, string>, pending: list<string>, changed: list<string>, held: list<string>, duplicates: list<string>, orphans: list<string>}
     */
    public function inspect(): array
    {
        $result = ['missing' => [], 'outdated' => [], 'pending' => [], 'changed' => [], 'held' => [], 'duplicates' => [], 'orphans' => []];

        $ran = array_flip($this->ran());
        $ranNames = [];

        foreach (array_keys($ran) as $migration) {
            $ranNames[$this->nameOf($migration)] = true;
        }

        $published = $this->publishedFiles();
        $originals = $this->originals($ran);

        foreach ($this->stubs() as $name => $stub) {
            $files = $published[$name] ?? [];
            $renamed = $this->renamedCopies($name, $stub, $published);
            $renamedHasRun = array_filter(array_keys($renamed), fn (string $file) => isset($ran[basename($file, '.php')])) !== [];
            $hasRun = $this->hasRun($name, $ranNames);

            // A generic name with something before it is only ours when the
            // code is. Such a copy that has run shows that the stub has. One
            // that has not may be the host's, for another database say, and is
            // not ours to run or to have deleted.
            if ($this->mayBelongToHost($name)) {
                $hasRun = $hasRun || $renamedHasRun;
                $renamed = [];
            }

            if ($hasRun) {
                $copies = $renamedHasRun || $this->originalExists($name, $ranNames, $originals) ? 'duplicates' : 'orphans';

                foreach ($files as $file) {
                    $matches = $this->matches($file, $stub);

                    if (isset($ran[basename($file, '.php')])) {
                        if (! $matches) {
                            $result['changed'][] = $file;
                        }
                    } elseif ($this->mayBelongToHost($name) && ! $matches) {
                        $result['held'][] = $file;
                    } else {
                        $result[$copies][] = $file;
                    }
                }

                foreach (array_keys($renamed) as $file) {
                    if (! isset($ran[basename($file, '.php')])) {
                        $result[$copies][] = $file;
                    }
                }

                continue;
            }

            if ($files === []) {
                $runnable = array_search(true, $renamed, true);

                if ($runnable === false) {
                    $result['missing'][$name] = $stub;
                } else {
                    $result['pending'][] = $runnable;
                }

                continue;
            }

            $current = array_values(array_filter($files, fn (string $file) => $this->matches($file, $stub)));

            if ($current !== []) {
                $result['pending'][] = $current[0];
            } elseif ($this->mayBelongToHost($name)) {
                array_push($result['held'], ...$files);
            } else {
                $result['outdated'][$files[0]] = $stub;
                $result['pending'][] = $files[0];
            }
        }

        return $result;
    }

    /**
     * Publish the stubs this host still has to run, and refresh outdated
     * copies that have not run yet. Every other file is left alone.
     *
     * @throws RuntimeException when a file cannot be written
     */
    public function publish(): int
    {
        $plan = $this->inspect();
        $writes = $plan['outdated'];

        foreach ($plan['missing'] as $name => $stub) {
            $writes[$this->targetFor($name, $stub)] = $stub;
        }

        if ($writes === []) {
            return 0;
        }

        $this->files->ensureDirectoryExists(database_path('migrations'));

        foreach ($writes as $target => $stub) {
            if ($this->files->put($target, $this->files->get($stub)) === false) {
                throw new RuntimeException("Could not write {$target}.");
            }
        }

        return count($writes);
    }

    /**
     * The paths to hand `migrate --realpath --path`. Never empty: with no
     * paths `migrate` falls back to every path in the application.
     *
     * @return list<string>
     */
    public function pathsToRun(): array
    {
        return array_merge([$this->updatesPath()], $this->inspect()['pending']);
    }

    /**
     * Whether laravelcrm:update would run any migration file that is on disk.
     */
    public function hasPending(): bool
    {
        $updates = array_keys(app('migrator')->getMigrationFiles([$this->updatesPath()]));

        return array_diff($updates, $this->ran()) !== [] || $this->inspect()['pending'] !== [];
    }

    /**
     * Migrations that have not run and are not this package's: the host's own
     * and other packages'.
     *
     * @return list<string>
     */
    public function otherPending(): array
    {
        $migrator = app('migrator');

        $all = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
        $updates = $migrator->getMigrationFiles([$this->updatesPath()]);
        $plan = $this->inspect();

        $ours = array_map(
            fn (string $file) => basename($file, '.php'),
            array_merge($plan['pending'], $plan['held'], $plan['duplicates'], $plan['orphans'])
        );

        return array_values(array_diff(array_keys($all), array_keys($updates), $ours, $this->ran()));
    }

    /**
     * Whether a stub has run here, under its own name or a longer one that
     * ends in it. A host that renames its migrations, say by putting `crm_`
     * before each of ours, has still run them, and a second run would fail on
     * the table that is already there.
     *
     * Only for the names that say they are this package's. A generic one with
     * something before it, such as re_create_permission_tables, may be the
     * host's, so inspect() goes by its code: see renamedCopies().
     *
     * @param  array<string, true>  $ranNames
     */
    protected function hasRun(string $name, array $ranNames): bool
    {
        if (isset($ranNames[$name]) || $this->mayBelongToHost($name)) {
            return isset($ranNames[$name]);
        }

        foreach (array_keys($ranNames) as $ran) {
            if (str_ends_with($ran, '_'.$name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the file that ran a stub here is still there.
     *
     * It is gone when the files were never committed, say, and someone has since
     * committed the ones another database published, with other timestamps.
     *
     * @param  array<string, true>  $ranNames
     * @param  array<string, true>  $originals  see originals()
     */
    protected function originalExists(string $name, array $ranNames, array $originals): bool
    {
        // Recorded under its own name, so one with a longer name is another
        // migration, such as a host's that fills a column of ours.
        if (isset($ranNames[$name])) {
            return isset($originals[$name]);
        }

        return $this->hasRun($name, $originals);
    }

    /**
     * The names of the migrations that have run and whose file is still in one
     * of the paths `migrate` reads.
     *
     * @param  array<string, int>  $ran
     * @return array<string, true>
     */
    protected function originals(array $ran): array
    {
        $migrator = app('migrator');
        $names = [];

        foreach (array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]))) as $migration) {
            if (isset($ran[$migration])) {
                $names[$this->nameOf($migration)] = true;
            }
        }

        return $names;
    }

    /**
     * The host's files that are a stub under a longer name, as in hasRun(), and
     * whether `migrate` can run each.
     *
     * It gets the class name from the file name, so a stub with a named class
     * runs only if the host renamed the class as well. Updates up to 2.7.9 put
     * the old class name back, and running that is a fatal error.
     *
     * A file with any other code is not ours to run, or to call a copy: it may
     * be a migration the host wrote to rebuild one of our tables.
     *
     * @param  array<string, list<string>>  $published
     * @return array<string, bool>
     */
    protected function renamedCopies(string $name, string $stub, array $published): array
    {
        $copies = [];

        foreach ($published as $longer => $files) {
            if (! str_ends_with($longer, '_'.$name)) {
                continue;
            }

            $shipped = $this->files->get($stub);

            foreach ($files as $file) {
                $contents = $this->files->get($file);

                // As Migrator::getMigrationClass() has it.
                $class = Str::studly(implode('_', array_slice(explode('_', basename($file, '.php')), 4)));

                if ($this->isSameCode($contents, preg_replace('/^class \w+/m', 'class '.$class, $shipped))) {
                    $copies[$file] = true;
                } elseif ($this->isSameCode($contents, $shipped)) {
                    $copies[$file] = false;
                }
            }
        }

        return $copies;
    }

    /**
     * Whether a migration name says nothing about this package, so that a host
     * or another package may well have a migration of the same name.
     */
    protected function mayBelongToHost(string $name): bool
    {
        return ! str_contains($name, 'laravel_crm');
    }

    /**
     * Every stub, by the name it is published under.
     *
     * Read off disk rather than from the publish map, which is only registered
     * in the console; the system check needs this on a web request.
     *
     * @return array<string, string>
     */
    protected function stubs(): array
    {
        $stubs = [];

        foreach ($this->files->glob(__DIR__.'/../../database/migrations/*.php.stub') as $stub) {
            $name = basename($stub, '.php.stub');

            $stubs[self::PUBLISHED_AS[$name] ?? $name] = $stub;
        }

        return $stubs;
    }

    /**
     * The files in the host's database/migrations, by name.
     *
     * @return array<string, list<string>>
     */
    protected function publishedFiles(): array
    {
        $files = [];

        foreach ($this->files->glob(database_path('migrations').DIRECTORY_SEPARATOR.'*_*.php') as $file) {
            $files[$this->nameOf($file)][] = $file;
        }

        return $files;
    }

    /**
     * The migrations recorded on the default connection, which is the one
     * `migrate` uses. Before Laravel 13.17 a `migrate` leaves the shared
     * repository on the connection it ran on, so when one process updates
     * several databases it would answer for an earlier one.
     *
     * @return list<string>
     */
    protected function ran(): array
    {
        $repository = clone app('migrator')->getRepository();
        $repository->setSource(null);

        return $repository->repositoryExists() ? $repository->getRan() : [];
    }

    /**
     * Where to publish a stub, as the service provider's publish map has it.
     */
    protected function targetFor(string $name, string $stub): string
    {
        $previous = '2024_01_01_000000';

        foreach (ServiceProvider::pathsToPublish(LaravelCrmServiceProvider::class, 'migrations') as $from => $to) {
            if (basename($from) !== basename($stub)) {
                // A five-digit time sorts after every six-digit one it is a
                // prefix of, hence the 9.
                if (preg_match(self::TIMESTAMP, basename($to), $parts)) {
                    $previous = $parts[1].str_pad($parts[2], 6, '9');
                }

                continue;
            }

            // The provider globs for `*_{name}.php`, which also finds a host
            // file with a longer name. The map is in running order, a second
            // or more apart, so one second after the entry before it is free.
            $file = $this->nameOf($to) === $name
                ? basename($to)
                : Carbon::createFromFormat('Y_m_d_His', $previous)->addSecond()->format('Y_m_d_His').'_'.$name.'.php';

            return database_path('migrations').DIRECTORY_SEPARATOR.$file;
        }

        throw new RuntimeException("No publish path is registered for {$name}. Run this command from the console.");
    }

    protected function updatesPath(): string
    {
        return realpath(__DIR__.'/../../database/updates');
    }

    protected function nameOf(string $file): string
    {
        return preg_replace(self::TIMESTAMP, '', basename($file, '.php'));
    }

    /**
     * Whether a file is still the stub it was published from, whatever a code
     * formatter or git has done to its layout since.
     */
    protected function matches(string $file, string $stub): bool
    {
        return $this->isSameCode($this->files->get($file), $this->files->get($stub));
    }

    protected function isSameCode(string $published, string $shipped): bool
    {
        return $published === $shipped || $this->codeOf($published) === $this->codeOf($shipped);
    }

    /**
     * What a migration does, without what a formatter such as Pint may change:
     * whitespace, comments, imports, quotes, trailing commas, empty statements,
     * how a class name is qualified, the quotes around a heredoc's label and
     * the empty brackets of `new class ()`. Nor what git may: line endings,
     * which are part of the text inside a heredoc.
     *
     * @return list<string>
     */
    protected function codeOf(string $contents): array
    {
        $code = [];
        $depth = 0;
        $inImport = false;

        foreach (PhpToken::tokenize(str_replace("\r\n", "\n", $contents)) as $token) {
            if ($inImport) {
                $inImport = $token->text !== ';';

                continue;
            }

            if ($token->isIgnorable() || ($token->is(';') && end($code) === ';')) {
                continue;
            }

            // Not the `use` of a trait or a closure, which are inside braces.
            if ($depth === 0 && $token->is(T_USE)) {
                $inImport = true;

                continue;
            }

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
            } elseif ($token->is([')', ']']) && end($code) === ',') {
                array_pop($code);
            }

            // `new class ()`, as PSR-12 has it, for `new class`.
            if ($token->is(')') && array_slice($code, -3) === ['new', 'class', '(']) {
                array_pop($code);

                continue;
            }

            $code[] = match (true) {
                $token->is(T_CONSTANT_ENCAPSED_STRING) => "'".substr($token->text, 1, -1)."'",
                $token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) => class_basename($token->text),
                // <<<'HTML', which Pint makes of a <<<HTML that has nothing to
                // fill in. One that has differs in the tokens that follow.
                $token->is(T_START_HEREDOC) => '<<<'.trim(substr($token->text, 3), " \t\r\n'\""),
                default => $token->text,
            };
        }

        return $code;
    }
}
