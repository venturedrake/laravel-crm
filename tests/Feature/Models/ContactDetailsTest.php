<?php

use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;

test('email polymorphic relation to person', function () {
    $person = Person::create(['first_name' => 'Jane']);

    $email = $person->emails()->create(['address' => 'jane@example.com', 'type' => 'work', 'primary' => true]);

    expect($email->address)->toBe('jane@example.com');
    expect($email->primary)->toBeTrue();
    expect($email->emailable->id)->toBe($person->id);
});

test('phone polymorphic relation to person', function () {
    $person = Person::create(['first_name' => 'Bob']);

    $phone = $person->phones()->create(['number' => '+61400000000', 'type' => 'mobile', 'primary' => true]);

    expect($phone->number)->toBe('+61400000000');
    expect($phone->type)->toBe('mobile');
    expect($phone->phoneable->id)->toBe($person->id);
});

test('get primary email returns only primary record', function () {
    $person = Person::create(['first_name' => 'P']);
    $person->emails()->create(['address' => 'a@example.com', 'primary' => false]);
    $primary = $person->emails()->create(['address' => 'b@example.com', 'primary' => true]);

    expect($person->getPrimaryEmail()->id)->toBe($primary->id);
});

test('primary email falls back to the only address', function (string $model, array $emails, ?string $expected) {
    // A neighbour's addresses must not count towards this contact's.
    $model::create(['first_name' => 'Other', 'name' => 'Other', 'title' => 'Other'])
        ->emails()->create(['address' => 'other@example.com', 'primary' => 0]);

    $contact = $model::create(['first_name' => 'P', 'name' => 'P', 'title' => 'P']);

    foreach ($emails as $address => $primary) {
        $contact->emails()->create(['address' => $address, 'primary' => $primary]);
    }

    $eager = $model::with('primaryEmail')->find($contact->id);

    expect($model::find($contact->id)->getPrimaryEmail()?->address)->toBe($expected)
        ->and($eager->primaryEmail?->address)->toBe($expected)
        ->and($eager->getPrimaryEmail()?->address)->toBe($expected);
})->with([
    'person' => Person::class,
    'organization' => Organization::class,
    'lead' => Lead::class,
])->with([
    'no address' => [[], null],
    'one, not primary' => [['a@example.com' => 0], 'a@example.com'],
    'one, primary' => [['a@example.com' => 1], 'a@example.com'],
    'several, one primary' => [['a@example.com' => 0, 'b@example.com' => 1], 'b@example.com'],
    'several, none primary' => [['a@example.com' => 0, 'b@example.com' => 0], null],
]);

test('a deleted address does not count as another address', function () {
    $person = Person::create(['first_name' => 'P']);
    $person->emails()->create(['address' => 'old@example.com', 'primary' => 1])->delete();
    $person->emails()->create(['address' => 'a@example.com', 'primary' => 0]);

    expect($person->getPrimaryEmail()?->address)->toBe('a@example.com')
        ->and(Person::with('primaryEmail')->find($person->id)->primaryEmail?->address)->toBe('a@example.com');
});

test('get primary phone returns only primary record', function () {
    $person = Person::create(['first_name' => 'P']);
    $person->phones()->create(['number' => '111', 'primary' => false]);
    $primary = $person->phones()->create(['number' => '222', 'primary' => true]);

    expect($person->getPrimaryPhone()->id)->toBe($primary->id);
});

test('email uses prefixed table', function () {
    expect((new Email)->getTable())->toBe('crm_emails');
});

test('phone uses prefixed table', function () {
    expect((new Phone)->getTable())->toBe('crm_phones');
});
