<?php

namespace VentureDrake\LaravelCrm\Tests;

use Illuminate\Filesystem\Filesystem;

/**
 * A TestCase whose database and public paths are a throwaway directory.
 *
 * For suites that really run laravelcrm:update, which publishes migrations
 * into database/migrations and assets into public/. Testbench's own directory,
 * and whatever earlier runs left there, must not be in play. Like
 * ScratchPublicPathTestCase, the paths are set before the service provider
 * boots, because the provider resolves the published migration names while
 * registering its publish map.
 */
abstract class ScratchDatabasePathTestCase extends TestCase
{
    protected string $scratchDatabasePath;

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        // One path per process, not per test or per suite: most published
        // stubs declare a named class, and the migrator only reuses an
        // already-declared class when it comes from the same file. A second
        // path would redeclare it and fatal.
        $this->scratchDatabasePath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'crm-scratch-database-'.getmypid();

        (new Filesystem)->ensureDirectoryExists($this->scratchDatabasePath.DIRECTORY_SEPARATOR.'migrations');

        $app->useDatabasePath($this->scratchDatabasePath);

        // laravelcrm:update also republishes the front-end assets.
        $app->usePublicPath($this->scratchDatabasePath.DIRECTORY_SEPARATOR.'public');
    }

    protected function tearDown(): void
    {
        if (isset($this->scratchDatabasePath) && is_dir($this->scratchDatabasePath)) {
            (new Filesystem)->deleteDirectory($this->scratchDatabasePath);
        }

        parent::tearDown();
    }
}
