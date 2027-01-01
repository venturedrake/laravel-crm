<?php

namespace VentureDrake\LaravelCrm\Livewire\Leads;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use VentureDrake\LaravelCrm\Livewire\Leads\Traits\HasLeadCommon;
use VentureDrake\LaravelCrm\Livewire\Traits\GeneratesContactTitle;
use VentureDrake\LaravelCrm\Livewire\Traits\HasOrganizationSuggest;
use VentureDrake\LaravelCrm\Livewire\Traits\HasPersonSuggest;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Setting;

class LeadCreate extends Component
{
    use AuthorizesRequests, HasLeadCommon;
    use GeneratesContactTitle;
    use HasOrganizationSuggest;
    use HasPersonSuggest;

    public $fromModelType;

    public $fromModelId;

    protected $fromModel;

    public function mount()
    {
        $this->currency = Setting::currency()->value ?? 'USD';
        $this->address_country = app('laravel-crm.settings')->get('country', 'United States');
        $this->pipeline = Pipeline::where('model', get_class(new Lead))->first();
        $this->pipeline_stage_id = $this->pipeline?->pipelineStages->first()?->id;
        $this->user_owner_id = auth()->user()->id;

        switch ($this->fromModelType) {
            case 'person':
                if ($person = Person::find($this->fromModelId)) {
                    $this->fromModel = $person;
                    $this->person_id = $person->id;
                    $this->person_name = $person->name;
                }
                break;

            case 'organization':
                if ($organization = Organization::find($this->fromModelId)) {
                    $this->fromModel = $organization;
                    $this->organization_id = $organization->id;
                    $this->organization_name = $organization->name;
                }
                break;
        }

        if (request()->has('stage')) {
            $this->pipeline_stage_id = request()->stage;
        }
    }

    public function updatedPersonName($value)
    {
        if (! $this->organization_name) {
            $this->generateTitleString($value);
        }
    }

    public function updatedOrganizationName($value)
    {
        $this->generateTitleString($value);
    }

    protected function generateTitleString($value)
    {
        $this->updateGeneratedTitle($value, 'lead');
    }

    public function save()
    {
        $this->authorize('create', Lead::class);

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

        $lead = $this->leadService->create($request, $person ?? null, $organization ?? null);

        $this->saveCustomFields($lead);

        $this->success(
            ucfirst(trans('laravel-crm::lang.lead_created_successfully')),
            redirectTo: route('laravel-crm.leads.index')
        );
    }

    public function render()
    {
        return view('laravel-crm::livewire.leads.lead-create');
    }
}
