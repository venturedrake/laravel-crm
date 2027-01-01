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

        if ($email = $lead->getPrimaryEmail()) {
            $this->email = $email->address;
            $this->email_type = $email->type ?: 'work';
        }

        if ($phone = $lead->getPrimaryPhone()) {
            $this->phone = $phone->number;
            $this->phone_type = $phone->type ?: 'mobile';
        }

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
        return view('laravel-crm::livewire.leads.lead-edit');
    }
}
