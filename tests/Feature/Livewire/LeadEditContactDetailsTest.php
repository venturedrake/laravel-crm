<?php

use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Leads\LeadEdit;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Person;

/*
 * The lead edit form fills in its contact's email and phone, and saving copies
 * the form's to a new person. Entering another name must not give that person
 * the old contact's details, which as their only ones would also be where
 * their quotes and invoices are sent (#187).
 */

class DetailsLeadEdit extends LeadEdit
{
    public function render()
    {
        return '<div></div>';
    }
}

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
    Gate::before(fn () => true);
});

function personWithDetails(bool $primary): Person
{
    $person = Person::create(['first_name' => 'Pat']);
    $person->emails()->create(['address' => 'pat@example.com', 'type' => 'home', 'primary' => $primary]);
    $person->phones()->create(['number' => '+61400000000', 'type' => 'work', 'primary' => $primary]);

    return $person;
}

function leadEditForm(array $attributes)
{
    return Livewire::test(DetailsLeadEdit::class, ['lead' => Lead::create(['title' => 'A lead', 'currency' => 'USD', ...$attributes])]);
}

it('does not give a new contact the old one\'s email and phone', function (bool $primary) {
    $pat = personWithDetails($primary);

    leadEditForm(['person_id' => $pat->id])
        ->assertSet('email', 'pat@example.com')
        ->assertSet('phone', '+61400000000')
        ->set('person_name', 'Quinn Jones')
        ->assertSet('person_id', null)
        ->assertSet('email', null)
        ->assertSet('email_type', 'work')
        ->assertSet('phone', null)
        ->assertSet('phone_type', 'mobile')
        ->call('save')
        ->assertHasNoErrors();

    $quinn = Lead::sole()->person;

    expect($quinn->name)->toBe('Quinn Jones')
        ->and($quinn->emails()->count())->toBe(0)
        ->and($quinn->phones()->count())->toBe(0)
        ->and($pat->emails()->count())->toBe(1)
        ->and($pat->phones()->count())->toBe(1);
})->with(['not marked primary' => false, 'marked primary' => true]);

it('keeps an email and phone typed for the new contact', function (array $order) {
    $form = leadEditForm(['person_id' => personWithDetails(false)->id]);

    foreach ($order as $property => $value) {
        $form->set($property, $value);
    }

    $form->call('save')->assertHasNoErrors();

    $quinn = Lead::sole()->person;

    expect($quinn->name)->toBe('Quinn Jones')
        ->and($quinn->getPrimaryEmail()->address)->toBe('quinn@example.com')
        ->and($quinn->getPrimaryPhone()->number)->toBe('+61411111111');
})->with([
    'after the name' => [['person_name' => 'Quinn Jones', 'email' => 'quinn@example.com', 'phone' => '+61411111111']],
    'before the name' => [['email' => 'quinn@example.com', 'phone' => '+61411111111', 'person_name' => 'Quinn Jones']],
]);

it('shows the details again when the lead\'s own contact is picked again', function () {
    $pat = personWithDetails(false);

    leadEditForm(['person_id' => $pat->id])
        ->set('person_name', 'Pa')
        ->assertSet('email', null)
        ->call('linkPerson', $pat->id)
        ->assertSet('email', 'pat@example.com')
        ->assertSet('email_type', 'home')
        ->assertSet('phone', '+61400000000')
        ->assertSet('phone_type', 'work');
});

it('does not show the old contact\'s details beside another existing contact', function () {
    $quinn = Person::create(['first_name' => 'Quinn']);

    leadEditForm(['person_id' => personWithDetails(false)->id])
        ->call('linkPerson', $quinn->id)
        ->assertSet('email', null)
        ->assertSet('phone', null);
});

it('still gives a new contact the details of a lead that had none', function () {
    $lead = Lead::create(['title' => 'A lead', 'currency' => 'USD']);
    $lead->emails()->create(['address' => 'lead@example.com', 'primary' => false]);

    Livewire::test(DetailsLeadEdit::class, ['lead' => $lead])
        ->set('person_name', 'Quinn Jones')
        ->call('save')
        ->assertHasNoErrors();

    expect($lead->fresh()->person->getPrimaryEmail()->address)->toBe('lead@example.com');
});

it('keeps a type picked for the new contact before the name', function (Closure $person, array $types) {
    $form = leadEditForm(['person_id' => $person()->id]);

    foreach ($types as $property => $value) {
        $form->set($property, $value);
    }

    $form->set('person_name', 'Quinn Jones')
        ->assertSet('email', null)
        ->assertSet('phone', null)
        ->set('email', 'quinn@example.com')
        ->set('phone', '+61411111111')
        ->call('save')
        ->assertHasNoErrors();

    $quinn = Lead::sole()->person;

    expect($quinn->getPrimaryEmail()->type)->toBe($types['email_type'])
        ->and($quinn->getPrimaryPhone()->type)->toBe($types['phone_type']);
})->with([
    'the old contact has no details' => [fn () => Person::create(['first_name' => 'Pat']), ['email_type' => 'home', 'phone_type' => 'fax']],
    'the old contact has details' => [fn () => personWithDetails(false), ['email_type' => 'other', 'phone_type' => 'fax']],
]);

it('keeps the old contact\'s email and phone when they are entered again for the new one', function () {
    // As the form sends it: it cleared them, and there is no update for a
    // value that is back to what the server has.
    leadEditForm(['person_id' => personWithDetails(false)->id])
        ->update(updates: ['contactCleared' => true, 'person_name' => 'Quinn Jones'])
        ->assertSet('person_id', null)
        ->call('save')
        ->assertHasNoErrors();

    $quinn = Lead::sole()->person;

    expect($quinn->name)->toBe('Quinn Jones')
        ->and($quinn->getPrimaryEmail()->address)->toBe('pat@example.com')
        ->and($quinn->getPrimaryPhone()->number)->toBe('+61400000000');
});

it('clears the details again after the lead\'s own contact was picked again', function () {
    $pat = personWithDetails(false);

    leadEditForm(['person_id' => $pat->id])
        ->set('person_name', 'Pa')
        ->call('linkPerson', $pat->id)
        ->assertSet('phone', '+61400000000')
        ->set('person_name', 'Quinn Jones')
        ->assertSet('email', null)
        ->assertSet('phone', null);
});
