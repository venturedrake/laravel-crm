<?php

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Profile\UpdateProfileInformationForm;

/*
 * Mary's card escapes its title and subtitle itself. Passing them as
 * title="{{ ... }}" escapes them a second time, and the page shows `&#039;` (#188).
 */

beforeEach(function () {
    $this->actingAsUser();
});

test('the profile information subtitle shows its apostrophe', function () {
    $html = Livewire::test(UpdateProfileInformationForm::class)->html();

    expect($html)
        ->toContain('Update your account&#039;s profile information and email address.')
        ->not->toContain('&amp;#039;');
});

test('special characters in the card heading are escaped exactly once', function (string $key) {
    // Load the group first: a group that already has lines is not read from its file.
    app('translator')->load('laravel-crm', 'lang', 'en');
    app('translator')->addLines(["lang.{$key}" => '<b>L\'été</b> & "co"'], 'en', 'laravel-crm');

    $html = Livewire::test(UpdateProfileInformationForm::class)->html();

    expect($html)
        ->toContain('&lt;b&gt;L&#039;été&lt;/b&gt; &amp; &quot;co&quot;')
        ->not->toContain('<b>L')
        ->not->toContain('&amp;lt;')
        ->not->toContain('&amp;#039;');
})->with(['profile_information', 'profile_information_subtitle']);
