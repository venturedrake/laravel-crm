<?php

/*
 * Mary's `<x-mary-input money />` (organization annual revenue, issue #156)
 * runs `new Currency(...)` on init and `currency.getUnmasked()` on input and
 * blur. Mary does not bundle that class. It ships it as a standalone script
 * and leaves loading it to the host page. Without it, init throws
 * "Currency is not defined" and the typed value never reaches Livewire.
 *
 * There is no JS test runner in this package, so this is asserted statically
 * against the source and the committed build output, as PdfPreviewAssetsTest
 * does. Assets are content-hashed, so the lookup goes through the manifest.
 */

function moneyInputPackagePath(string $relative): string
{
    return __DIR__.'/../../'.$relative;
}

it('loads the Currency class that Mary money inputs depend on', function () {
    expect(file_get_contents(moneyInputPackagePath('resources/js/app.js')))
        ->toContain("import '../../vendor/robsontenorio/mary/libs/currency.js';");
});

it('ships the Currency global in the built app bundle', function () {
    // Guards against a stale or uncommitted build: the source import alone
    // does nothing for hosts, which only ever load public/vendor/laravel-crm.
    $manifestPath = moneyInputPackagePath('public/vendor/laravel-crm/manifest.json');

    expect(is_file($manifestPath))->toBeTrue('no built manifest — run `npm run build`');

    $manifest = json_decode(file_get_contents($manifestPath), true);
    $entry = moneyInputPackagePath('public/vendor/laravel-crm/'.$manifest['resources/js/app.js']['file']);

    expect(is_file($entry))->toBeTrue('manifest points at a missing app bundle');

    expect(file_get_contents($entry))
        ->toContain('window.Currency')
        ->toContain('getUnmasked');
});
