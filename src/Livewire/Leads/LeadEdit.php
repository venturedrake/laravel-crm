<?php

namespace VentureDrake\LaravelCrm\Livewire\Leads;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use VentureDrake\LaravelCrm\Livewire\Leads\Traits\HasLeadCommon;
use VentureDrake\LaravelCrm\Livewire\Traits\HasOrganizationSuggest;
use VentureDrake\LaravelCrm\Livewire\Traits\HasPersonSuggest;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;

class LeadEdit extends Component
{
    use AuthorizesRequests, HasLeadCommon;
    use HasOrganizationSuggest;
    use HasPersonSuggest;

    public ?Lead $lead = null;

    /**
     * Whether the email and phone filled in from the lead's person have been
     * cleared, so that the same ones entered for a new person are kept. The
     * form sets it with the name: Livewire sends no update for a value that is
     * what the server has already.
     */
    public bool $contactCleared = false;

    public function mount(Lead $lead)
    {
        $this->lead = $lead;
        $this->organization_id = $lead->organization ? $lead->organization->id : null;
        $this->organization_name = $lead->organization ? $lead->organization->name : null;
        $this->person_id = $lead->person ? $lead->person->id : null;
        $this->person_name = $lead->person ? $lead->person->name : null;

        $this->address_country = app('laravel-crm.settings')->get('country', 'United States');

        if ($address = $lead->getPrimaryAddress()) {
            $this->address_line_1 = $address->line1;
            $this->address_line_2 = $address->line2;
            $this->address_line_3 = $address->line3;
            $this->address_suburb = $address->city;
            $this->address_state = $address->state;
            $this->address_postcode = $address->code;
            $this->address_country = $address->country;
        }

        $this->fillContactDetails();

        $this->title = $lead->title;
        $this->description = $lead->description;
        $this->amount = $lead->amount / 100;
        $this->currency = $lead->currency;
        $this->pipeline = Pipeline::where('model', get_class(new Lead))->first();
        $this->pipeline_stage_id = $lead->pipelineStage->id ?? null;
        $this->labels = $lead->labels->pluck('id')->toArray();
        $this->user_owner_id = $lead->ownerUser->id ?? null;
        $this->lead_source_id = $lead->lead_source_id;

        $this->loadCustomFields($lead);
    }

    /**
     * The email and phone the form is filled in with, by property.
     *
     * @return array<string, array{value: string, type: string}>
     */
    private function contactDetails(): array
    {
        $email = $this->lead->getPrimaryEmail();
        $phone = $this->lead->getPrimaryPhone();

        return array_filter([
            'email' => $email ? ['value' => $email->address, 'type' => $email->type ?: 'work'] : null,
            'phone' => $phone ? ['value' => $phone->number, 'type' => $phone->type ?: 'mobile'] : null,
        ]);
    }

    private function fillContactDetails(): void
    {
        foreach ($this->contactDetails() as $field => $detail) {
            if (! $this->{$field}) {
                $this->{$field} = $detail['value'];
                $this->{$field.'_type'} = $detail['type'];
            }
        }
    }

    /**
     * The email and phone filled in are those of the lead's person. Saving
     * copies the form's to a new person, so they must not stay when another
     * name is entered. Anything the user changed does.
     *
     * The form clears them in the browser first, as the name is typed: clearing
     * them only here would overwrite what is typed in them before the response
     * arrives. This is for a suggestion that is picked, and for a published
     * copy of the form.
     */
    protected function personLinkChanged(): void
    {
        if (! $person = $this->lead->person) {
            return;
        }

        if ((int) $this->person_id === $person->id) {
            $this->fillContactDetails();
            $this->contactCleared = false;

            return;
        }

        if ($this->contactCleared) {
            return;
        }

        $this->contactCleared = true;

        foreach ($this->contactDetails() as $field => $detail) {
            if ($this->{$field} !== $detail['value']) {
                continue;
            }

            $this->reset($field);

            if ($this->{$field.'_type'} === $detail['type']) {
                $this->reset($field.'_type');
            }
        }
    }

    protected function savedPhones(): array
    {
        return $this->isCreatingPerson() ? [] : [$this->lead->getPrimaryPhone()?->number];
    }

    protected function savedEmails(): array
    {
        return $this->isCreatingPerson() ? [] : [$this->lead->getPrimaryEmail()?->address];
    }

    /**
     * A new person takes the form's phone and email, so for them those are new.
     */
    private function isCreatingPerson(): bool
    {
        return $this->person_name && ! $this->person_id;
    }

    public function save()
    {
        $this->authorize('update', $this->lead);

        $this->validate();

        // Create a request object to pass to services
        $request = \VentureDrake\LaravelCrm\Http\Helpers\PublicProperties\asRequest($this);

        if ($this->person_name && ! $this->person_id) {
            $person = $this->personService->createFromRelated($request);
        } elseif ($this->person_id) {
            $person = Person::find($this->person_id);
        }

        if ($this->organization_name && ! $this->organization_id) {
            $organization = $this->organizationService->createFromRelated($request);
        } elseif ($this->organization_id) {
            $organization = Organization::find($this->organization_id);
        }

        $this->personService->linkToOrganization($person ?? null, $organization ?? null);

        $this->leadService->update($request, $this->lead, $person ?? null, $organization ?? null);

        $this->saveCustomFields($this->lead->fresh());

        $this->success(
            ucfirst(trans('laravel-crm::lang.lead_updated_successfully')),
            redirectTo: route('laravel-crm.leads.show', $this->lead)
        );
    }

    public function render()
    {
        $person = $this->lead->person;

        return view('laravel-crm::livewire.leads.lead-edit', [
            'filledContact' => $person ? ['id' => $person->id, 'name' => $person->name, 'details' => $this->contactDetails()] : null,
        ]);
    }
}
