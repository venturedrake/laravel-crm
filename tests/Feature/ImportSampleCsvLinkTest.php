<?php

use VentureDrake\LaravelCrm\Http\Controllers\OrganizationController;
use VentureDrake\LaravelCrm\Http\Controllers\PersonController;
use VentureDrake\LaravelCrm\Http\Controllers\UserController;

/*
 * Regression for #153: the "Download sample CSV" buttons are <x-mary-button link="...">,
 * which adds wire:navigate unless no-wire-navigate is set. Livewire then fetches the CSV
 * over XHR and swaps it in as the page body, so Content-Disposition: attachment is ignored.
 */

dataset('import sample views', [
    'organizations' => ['organizations/organization-import.blade.php', 'organizations'],
    'people' => ['people/person-import.blade.php', 'people'],
    'users' => ['users/user-import.blade.php', 'users'],
]);

test('sample csv buttons opt out of wire:navigate', function (string $view, string $entity) {
    $source = file_get_contents(__DIR__.'/../../resources/views/livewire/'.$view);

    preg_match_all('/<x-mary-button\b[^>]*?\/>/s', $source, $matches);

    $sampleButtons = array_values(array_filter(
        $matches[0],
        fn (string $tag) => str_contains($tag, "route('laravel-crm.{$entity}.import.sample')")
    ));

    expect($sampleButtons)->toHaveCount(2);

    foreach ($sampleButtons as $tag) {
        expect($tag)->toMatch('/\sno-wire-navigate\b/');
    }
})->with('import sample views');

test('sample csv responses are served as attachments', function (string $controller, string $filename) {
    $response = app($controller)->sampleCsv();

    $disposition = $response->headers->get('Content-Disposition');

    expect($disposition)->toContain('attachment');
    expect($disposition)->toContain($filename);
})->with([
    'organizations' => [OrganizationController::class, 'organizations-import-sample.csv'],
    'people' => [PersonController::class, 'people-import-sample.csv'],
    'users' => [UserController::class, 'users-import-sample.csv'],
]);
