<?php

namespace VentureDrake\LaravelCrm\Support;

/**
 * Decides whether the CRM may call the version API at api.laravelcrm.com.
 *
 * The Settings middleware and UpdateController make that call when there is no
 * `install_id` row yet. A host app's test suite usually starts each test with an
 * empty database and cache, so every test that opened a CRM page made a real
 * request and registered a new install. The call is therefore skipped while
 * tests run, which is when the app environment is `testing`.
 *
 * A test that needs the call can opt in:
 *
 *     config(['laravel-crm.version_check_in_tests' => true]);
 *
 * and should bind a fake Guzzle client to `laravel-crm.version-client` as well;
 * binding one does not opt in by itself. The key is deliberately not in
 * `config/laravel-crm.php`: it is a switch for tests, not an install setting.
 */
class VersionCheck
{
    /**
     * Whether the version API may be called in this environment.
     */
    public static function enabled(): bool
    {
        return ! app()->runningUnitTests()
            || (bool) config('laravel-crm.version_check_in_tests', false);
    }
}
