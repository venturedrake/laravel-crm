<?php

namespace VentureDrake\LaravelCrm\Services;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Repositories\PersonRepository;
use VentureDrake\LaravelCrm\Support\AddressContent;
use VentureDrake\LaravelCrm\Support\UserOption;

class PersonService
{
    /**
     * @var PersonRepository
     */
    private $personRepository;

    /**
     * LeadService constructor.
     */
    public function __construct(PersonRepository $personRepository)
    {
        $this->personRepository = $personRepository;
    }

    public function create($request)
    {
        $person = Person::create([
            'external_id' => Uuid::uuid4()->toString(),
            'title' => $request->title,
            'first_name' => $request->first_name,
            'middle_name' => $request->middle_name,
            'last_name' => $request->last_name,
            'gender' => $request->gender,
            'birthday' => $request->birthday,
            'description' => $request->description,
            'user_owner_id' => UserOption::id($request->user_owner_id),
        ]);

        $this->updatePersonPhones($person, $request->phones);
        $this->updatePersonEmails($person, $request->emails);
        $this->updatePersonAddresses($person, $request->addresses);

        return $person;
    }

    public function createFromRelated($request)
    {
        $name = \VentureDrake\LaravelCrm\Http\Helpers\PersonName\firstLastFromName($request->person_name);

        $person = Person::create([
            'external_id' => Uuid::uuid4()->toString(),
            'first_name' => $name['first_name'],
            'last_name' => $name['last_name'] ?? null,
            'user_owner_id' => UserOption::id($request->user_owner_id ?? auth()->user()->id),
        ]);

        if ($request->phone) {
            $person->phones()->create([
                'external_id' => Uuid::uuid4()->toString(),
                'number' => $request->phone,
                'type' => $request->phone_type ?: 'mobile',
                'primary' => (($request->phone_primary) ? 1 : 0),
            ]);
        }

        if ($request->email) {
            $person->emails()->create([
                'external_id' => Uuid::uuid4()->toString(),
                'address' => $request->email,
                'type' => $request->email_type ?: 'work',
                'primary' => (($request->email_primary) ? 1 : 0),
            ]);
        }

        return $person;
    }

    /**
     * Link a person and an organization as related contacts, in both directions,
     * when they are saved together on a lead, deal, quote, order, invoice or
     * purchase order. Existing links are left as they are.
     */
    public function linkToOrganization(?Person $person, ?Organization $organization): void
    {
        if (! $person || ! $organization) {
            return;
        }

        $person->contacts()->firstOrCreate([
            'entityable_type' => $organization->getMorphClass(),
            'entityable_id' => $organization->id,
        ]);

        $organization->contacts()->firstOrCreate([
            'entityable_type' => $person->getMorphClass(),
            'entityable_id' => $person->id,
        ]);
    }

    public function update(Person $person, $request)
    {
        $person->update([
            'title' => $request->title,
            'first_name' => $request->first_name,
            'middle_name' => $request->middle_name,
            'last_name' => $request->last_name,
            'gender' => $request->gender,
            'birthday' => $request->birthday,
            'description' => $request->description,
            'user_owner_id' => UserOption::id($request->user_owner_id),
        ]);

        $this->updatePersonPhones($person, $request->phones);
        $this->updatePersonEmails($person, $request->emails);
        $this->updatePersonAddresses($person, $request->addresses);

        return $person;
    }

    protected function updatePersonPhones($person, $phones)
    {
        if ($phones === null) {
            return;
        }

        $phoneIds = [];
        if ($phones) {
            foreach ($phones as $phoneRequest) {
                if ($phoneRequest['id'] && $phone = Phone::find($phoneRequest['id'])) {
                    $phone->update([
                        'number' => $phoneRequest['number'],
                        'type' => $phoneRequest['type'],
                        'primary' => ((isset($phoneRequest['primary']) && $phoneRequest['primary'] == 'on') ? 1 : 0),
                    ]);
                    $phoneIds[] = $phone->id;
                } elseif ($phoneRequest['number']) {
                    $phone = $person->phones()->create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'number' => $phoneRequest['number'],
                        'type' => $phoneRequest['type'],
                        'primary' => ((isset($phoneRequest['primary']) && $phoneRequest['primary'] == 'on') ? 1 : 0),
                    ]);
                    $phoneIds[] = $phone->id;
                }
            }
        }

        foreach ($person->phones as $phone) {
            if (! in_array($phone->id, $phoneIds)) {
                $phone->delete();
            }
        }
    }

    protected function updatePersonEmails($person, $emails)
    {
        if ($emails === null) {
            return;
        }

        $emailIds = [];

        if ($emails) {
            foreach ($emails as $emailRequest) {
                $subscribed = array_key_exists('subscribed', $emailRequest)
                    ? (bool) $emailRequest['subscribed']
                    : true;

                if ($emailRequest['id'] && $email = Email::find($emailRequest['id'])) {
                    $email->update([
                        'address' => $emailRequest['address'],
                        'type' => $emailRequest['type'],
                        'primary' => ((isset($emailRequest['primary']) && $emailRequest['primary'] == 'on') ? 1 : 0),
                        'subscribed' => $subscribed,
                        'unsubscribed_at' => $subscribed ? null : ($email->unsubscribed_at ?? now()),
                    ]);

                    $emailIds[] = $email->id;
                } elseif ($emailRequest['address']) {
                    $email = $person->emails()->create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'address' => $emailRequest['address'],
                        'type' => $emailRequest['type'],
                        'primary' => ((isset($emailRequest['primary']) && $emailRequest['primary'] == 'on') ? 1 : 0),
                        'subscribed' => $subscribed,
                    ]);

                    $emailIds[] = $email->id;
                }
            }
        }

        foreach ($person->emails as $email) {
            if (! in_array($email->id, $emailIds)) {
                $email->delete();
            }
        }
    }

    protected function updatePersonAddresses($person, $addresses)
    {
        if ($addresses === null) {
            return;
        }

        $addressIds = [];

        if ($addresses) {
            foreach ($addresses as $addressRequest) {
                // The form adds an empty address with the default country
                // when there is none (#168). A blank address is not saved;
                // one that was saved before is left out of $addressIds, so
                // the loop below deletes it.
                if (AddressContent::isBlank($addressRequest)) {
                    continue;
                }

                if (($addressRequest['id'] ?? null) && $address = Address::find($addressRequest['id'])) {
                    $address->update([
                        'address_type_id' => $addressRequest['type'] ?? null,
                        'address' => $addressRequest['address'] ?? null,
                        'name' => $addressRequest['name'] ?? null,
                        'contact' => $addressRequest['contact'] ?? null,
                        'phone' => $addressRequest['phone'] ?? null,
                        'line1' => $addressRequest['line1'],
                        'line2' => $addressRequest['line2'],
                        'line3' => $addressRequest['line3'],
                        'city' => $addressRequest['city'],
                        'state' => $addressRequest['state'],
                        'code' => $addressRequest['code'],
                        'country' => $addressRequest['country'],
                        'primary' => $addressRequest['primary'] ?? 0,
                    ]);

                    $addressIds[] = $address->id;
                } else {
                    $address = $person->addresses()->create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'address_type_id' => $addressRequest['type'] ?? null,
                        'address' => $addressRequest['address'] ?? null,
                        'name' => $addressRequest['name'] ?? null,
                        'contact' => $addressRequest['contact'] ?? null,
                        'phone' => $addressRequest['phone'] ?? null,
                        'line1' => $addressRequest['line1'],
                        'line2' => $addressRequest['line2'],
                        'line3' => $addressRequest['line3'],
                        'city' => $addressRequest['city'],
                        'state' => $addressRequest['state'],
                        'code' => $addressRequest['code'],
                        'country' => $addressRequest['country'],
                        'primary' => ((isset($addressRequest['primary']) && $addressRequest['primary'] == 'on') ? 1 : 0),
                    ]);

                    $addressIds[] = $address->id;
                }
            }
        }

        foreach ($person->addresses as $address) {
            if (! in_array($address->id, $addressIds)) {
                $address->delete();
            }
        }
    }
}
