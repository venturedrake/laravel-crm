<?php

use Illuminate\Support\Facades\DB;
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

/*
 * Issue #187: a contact's only email or phone is the primary one, marked or
 * not. Each case is a list of [value, primary] rows and the value expected.
 */
dataset('contact details', [
    'email' => ['emails', 'address', 'primaryEmail', 'getPrimaryEmail'],
    'phone' => ['phones', 'number', 'primaryPhone', 'getPrimaryPhone'],
]);

/**
 * The detail as each of the three ways to read it finds it.
 */
function primaryDetailValues(Person|Organization|Lead $model, string $column, string $relation, string $getter): array
{
    $class = $model::class;

    return [
        'getter' => $class::find($model->id)->{$getter}()?->{$column},
        'lazy relation' => $class::find($model->id)->{$relation}?->{$column},
        'eager relation' => $class::with($relation)->find($model->id)->{$getter}()?->{$column},
    ];
}

function samePrimaryDetail(?string $value): array
{
    return ['getter' => $value, 'lazy relation' => $value, 'eager relation' => $value];
}

test('the primary detail is the marked one or else the only one', function (string $details, string $column, string $relation, string $getter, array $rows, ?string $expected) {
    // Another contact's rows, before and after, must not count.
    Person::create(['first_name' => 'Before'])->{$details}()->create([$column => 'before', 'primary' => true]);

    $person = Person::create(['first_name' => 'P']);

    foreach ($rows as [$value, $primary]) {
        $person->{$details}()->create([$column => $value, 'primary' => $primary]);
    }

    Person::create(['first_name' => 'After'])->{$details}()->create([$column => 'after', 'primary' => false]);

    expect(primaryDetailValues($person, $column, $relation, $getter))->toBe(samePrimaryDetail($expected));
})->with('contact details')->with([
    'none' => [[], null],
    'one unmarked' => [[['a', false]], 'a'],
    'one marked' => [[['a', true]], 'a'],
    'several, one marked' => [[['a', false], ['b', true], ['c', false]], 'b'],
    'several, none marked' => [[['a', false], ['b', false]], null],
    'one and a blank row' => [[['', false], ['a', false]], 'a'],
    'one and a blank row that is marked' => [[['', true], ['a', false]], 'a'],
    'only a blank row' => [[['', true]], null],
]);

test('a deleted detail does not stop the only one left being primary', function (string $details, string $column, string $relation, string $getter) {
    $person = Person::create(['first_name' => 'P']);
    $person->{$details}()->create([$column => 'a', 'primary' => false]);
    $deleted = $person->{$details}()->create([$column => 'b', 'primary' => false]);

    expect(primaryDetailValues($person, $column, $relation, $getter))->toBe(samePrimaryDetail(null));

    $deleted->delete();

    expect(primaryDetailValues($person, $column, $relation, $getter))->toBe(samePrimaryDetail('a'));
})->with('contact details');

test('a person and an organization with the same id keep their own details', function (string $details, string $column, string $relation, string $getter) {
    $person = Person::create(['first_name' => 'P']);
    $organization = Organization::create(['name' => 'O']);
    expect($organization->id)->toBe($person->id);

    $person->{$details}()->create([$column => 'person', 'primary' => false]);
    $organization->{$details}()->create([$column => 'organization', 'primary' => false]);

    expect(primaryDetailValues($person, $column, $relation, $getter))->toBe(samePrimaryDetail('person'))
        ->and(primaryDetailValues($organization, $column, $relation, $getter))->toBe(samePrimaryDetail('organization'));
})->with('contact details');

test('the only detail is primary when it is encrypted', function (string $details, string $column, string $relation, string $getter) {
    config()->set('laravel-crm.encrypt_db_fields', true);

    $person = Person::create(['first_name' => 'P']);
    $only = $person->{$details}()->create([$column => 'a', 'primary' => false]);
    $person->{$details}()->create([$column => '', 'primary' => false]);

    expect(DB::table($only->getTable())->where('id', $only->id)->value($column))->not->toBe('a')
        ->and(primaryDetailValues($person, $column, $relation, $getter))->toBe(samePrimaryDetail('a'));
})->with('contact details');

test('a lead uses the only detail of its person, or its own without one', function (string $details, string $column, string $relation, string $getter) {
    $person = Person::create(['first_name' => 'P']);
    $person->{$details}()->create([$column => 'person', 'primary' => false]);

    $withPerson = Lead::create(['title' => 'With', 'person_id' => $person->id]);
    $withPerson->{$details}()->create([$column => 'lead', 'primary' => false]);

    $without = Lead::create(['title' => 'Without']);
    $without->{$details}()->create([$column => 'lead', 'primary' => false]);

    expect($withPerson->{$getter}()->{$column})->toBe('person')
        ->and(primaryDetailValues($without, $column, $relation, $getter))->toBe(samePrimaryDetail('lead'));
})->with('contact details');

test('an address is primary only if it is marked', function () {
    $person = Person::create(['first_name' => 'P']);
    $address = $person->addresses()->create(['line1' => 'Main street', 'primary' => false]);

    expect($person->getPrimaryAddress())->toBeNull();

    $address->update(['primary' => true]);

    expect($person->getPrimaryAddress()->id)->toBe($address->id);
});
