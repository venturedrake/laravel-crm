<?php

namespace VentureDrake\LaravelCrm\Services;

use Ramsey\Uuid\Uuid;
use VentureDrake\LaravelCrm\Models\Address;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Phone;
use VentureDrake\LaravelCrm\Repositories\OrganizationRepository;
use VentureDrake\LaravelCrm\Support\AddressContent;
use VentureDrake\LaravelCrm\Support\UserOption;

class OrganizationService
{
    /**
     * @var OrganizationRepository
     */
    private $organizationRepository;

    /**
     * LeadService constructor.
     */
    public function __construct(OrganizationRepository $organizationRepository)
    {
        $this->organizationRepository = $organizationRepository;
    }

    public function create($request)
    {
        $organization = Organization::create([
            'external_id' => Uuid::uuid4()->toString(),
            'name' => $request->name,
            'organization_type_id' => $request->organization_type_id,
            'vat_number' => $request->vat_number,
            'industry_id' => $request->industry_id,
            'timezone_id' => $request->timezone_id,
            'number_of_employees' => $request->number_of_employees,
            'annual_revenue' => $request->annual_revenue,
            'total_money_raised' => $request->total_money_raised,
            'linkedin' => $request->linkedin,
            'description' => $request->description,
            'user_owner_id' => UserOption::id($request->user_owner_id),
        ]);

        $this->updateOrganizationPhones($organization, $request->phones);
        $this->updateOrganizationEmails($organization, $request->emails);
        $this->updateOrganizationAddresses($organization, $request->addresses);

        return $organization;
    }

    /**
     * Create the organization a lead, deal, quote or order names by a new name.
     *
     * The address comes under either of two sets of keys (#167):
     * - the legacy controllers and v1 forms send the column names: `line1`,
     *   `line2`, `line3`, `city`, `state`, `code`, `country`;
     * - the Livewire lead and deal forms send `address_line_1`,
     *   `address_line_2`, `address_line_3`, `address_suburb`, `address_state`,
     *   `address_postcode`, `address_country`.
     *
     * No address is saved when nothing but the country was given.
     */
    public function createFromRelated($request)
    {
        $organization = Organization::create([
            'external_id' => Uuid::uuid4()->toString(),
            'name' => $request->organization_name,
            'organization_type_id' => $request->organization_type_id,
            'vat_number' => $request->vat_number,
            'industry_id' => $request->industry_id,
            'timezone_id' => $request->timezone_id,
            'number_of_employees' => $request->number_of_employees,
            'total_money_raised' => $request->total_money_raised,
            'linkedin' => $request->linkedin,
            'description' => $request->description,
            'user_owner_id' => UserOption::id($request->user_owner_id ?? auth()->user()->id),
        ]);

        $address = [
            'line1' => $this->requestValue($request, ['line1', 'address_line_1']),
            'line2' => $this->requestValue($request, ['line2', 'address_line_2']),
            'line3' => $this->requestValue($request, ['line3', 'address_line_3']),
            'city' => $this->requestValue($request, ['city', 'suburb', 'address_suburb']),
            'state' => $this->requestValue($request, ['state', 'address_state']),
            'code' => $this->requestValue($request, ['code', 'address_postcode']),
            'country' => $this->requestValue($request, ['country', 'address_country']),
        ];

        // The forms prefill the country, so an address nobody typed into still
        // arrives with one. Don't save that as the organization's address.
        if (! AddressContent::isBlank($address)) {
            $organization->addresses()->create([
                'external_id' => Uuid::uuid4()->toString(),
                ...$address,
                'primary' => 1,
            ]);
        }

        return $organization;
    }

    /**
     * The first non-blank value among the given request keys, so a blank key
     * of one set doesn't hide a filled key of the other.
     */
    protected function requestValue($request, array $keys)
    {
        foreach ($keys as $key) {
            $value = $request->input($key);

            if (trim((string) $value) !== '') {
                return $value;
            }
        }

        return null;
    }

    public function update(Organization $organization, $request)
    {
        $organization->update([
            'name' => $request->name,
            'organization_type_id' => $request->organization_type_id,
            'vat_number' => $request->vat_number,
            'industry_id' => $request->industry_id,
            'timezone_id' => $request->timezone_id,
            'number_of_employees' => $request->number_of_employees,
            'annual_revenue' => $request->annual_revenue,
            'total_money_raised' => $request->total_money_raised,
            'linkedin' => $request->linkedin,
            'description' => $request->description,
            'user_owner_id' => UserOption::id($request->user_owner_id),
        ]);

        $this->updateOrganizationPhones($organization, $request->phones);
        $this->updateOrganizationEmails($organization, $request->emails);
        $this->updateOrganizationAddresses($organization, $request->addresses);

        return $organization;
    }

    protected function updateOrganizationPhones($organization, $phones)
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
                    $phone = $organization->phones()->create([
                        'external_id' => Uuid::uuid4()->toString(),
                        'number' => $phoneRequest['number'],
                        'type' => $phoneRequest['type'],
                        'primary' => ((isset($phoneRequest['primary']) && $phoneRequest['primary'] == 'on') ? 1 : 0),
                    ]);
                    $phoneIds[] = $phone->id;
                }
            }
        }

        foreach ($organization->phones as $phone) {
            if (! in_array($phone->id, $phoneIds)) {
                $phone->delete();
            }
        }
    }

    protected function updateOrganizationEmails($organization, $emails)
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
                    $email = $organization->emails()->create([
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

        foreach ($organization->emails as $email) {
            if (! in_array($email->id, $emailIds)) {
                $email->delete();
            }
        }
    }

    protected function updateOrganizationAddresses($organization, $addresses)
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
                        'primary' => ((isset($addressRequest['primary']) && $addressRequest['primary'] == 'on') ? 1 : 0),
                    ]);

                    $addressIds[] = $address->id;
                } else {
                    $address = $organization->addresses()->create([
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

        foreach ($organization->addresses as $address) {
            if (! in_array($address->id, $addressIds)) {
                $address->delete();
            }
        }
    }
}
