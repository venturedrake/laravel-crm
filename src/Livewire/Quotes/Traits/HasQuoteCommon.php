<?php

namespace VentureDrake\LaravelCrm\Livewire\Quotes\Traits;

use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Http\Rules\ContactEmail;
use VentureDrake\LaravelCrm\Http\Rules\NotBeforeDate;
use VentureDrake\LaravelCrm\Http\Rules\PhoneNumber;
use VentureDrake\LaravelCrm\Livewire\Traits\HasLineItemPriceRules;
use VentureDrake\LaravelCrm\Livewire\Traits\HasLineItemQuantityRules;
use VentureDrake\LaravelCrm\Livewire\Traits\HasPdfTemplate;
use VentureDrake\LaravelCrm\Livewire\Traits\SavesWithModelProducts;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Services\OrganizationService;
use VentureDrake\LaravelCrm\Services\PersonService;
use VentureDrake\LaravelCrm\Services\QuoteService;
use VentureDrake\LaravelCrm\Traits\HasCustomFormFields;

trait HasQuoteCommon
{
    use HasCustomFormFields;
    use HasLineItemPriceRules;
    use HasLineItemQuantityRules;
    use HasPdfTemplate;
    use SavesWithModelProducts;
    use Toast;

    protected QuoteService $quoteService;

    protected PersonService $personService;

    protected OrganizationService $organizationService;

    public $person_id;

    public $person_name;

    public $phone;

    public $phone_type = 'mobile';

    public $email;

    public $email_type = 'work';

    public $organization_id;

    public $organization_name;

    public $address_line_1;

    public $address_line_2;

    public $address_line_3;

    public $address_suburb;

    public $address_state;

    public $address_postcode;

    public $address_country = 'United States';

    public $title;

    public $description;

    public $amount;

    public $reference;

    public $currency;

    public $issue_at;

    public $expire_at;

    public $terms;

    public $pipeline;

    public $pipeline_stage_id;

    public array $labels;

    public $user_owner_id;

    public array $products;

    public $sub_total = 0;

    public $discount = 0;

    public $tax = 0;

    public $adjustment = 0;

    public $total = 0;

    protected function customFieldsModel(): string
    {
        return Quote::class;
    }

    public function pdfTemplateDocType(): string
    {
        return 'quote';
    }

    protected function rules()
    {
        return array_merge([
            'person_name' => 'required_without_all:organization_name,organization_id|max:255',
            'person_id' => 'required_without_all:organization_name,organization_id,person_name|max:255',
            'organization_name' => 'required_without_all:person_name,person_id|max:255',
            'organization_id' => 'required_without_all:person_name,person_id,organization_name|max:255',
            'phone' => ['nullable', new PhoneNumber],
            'email' => ['nullable', new ContactEmail],
            'title' => 'required|max:255',
            'amount' => 'nullable|numeric',
            'issue_at' => ['nullable', 'date'],
            'expire_at' => ['nullable', 'date', new NotBeforeDate($this->issue_at, __('laravel-crm::lang.issue_date'))],
        ], $this->lineItemQuantityRules(), $this->lineItemPriceRules(), $this->pdfTemplateRules(), $this->customFieldRules());
    }

    protected function messages()
    {
        return array_merge([
            'person_name.required_without_all' => 'The contact person field is required if no organization.',
            'organization_name.required_without_all' => 'The organization field is required if no contact person.',
            'person_id.required_without_all' => 'The contact person field is required if no organization.',
            'organization_id.required_without_all' => 'The organization field is required of no contact person.',
        ], $this->lineItemQuantityMessages(), $this->customFieldMessages());
    }

    protected function validationAttributes()
    {
        return array_merge([
            'issue_at' => __('laravel-crm::lang.issue_date'),
            'expire_at' => __('laravel-crm::lang.expiry_date'),
        ], $this->customFieldValidationAttributes());
    }

    public function boot(QuoteService $quoteService, PersonService $personService, OrganizationService $organizationService): void
    {
        $this->quoteService = $quoteService;
        $this->personService = $personService;
        $this->organizationService = $organizationService;
    }

    public function mountCommon($quote = null)
    {
        $this->pipeline = Pipeline::where('model', get_class(new Quote))->first();
        $this->mountPdfTemplate($quote);
    }

    public function updateProducts($products, $sub_total = 0, $tax = 0, $total = 0): void
    {
        $this->products = $products;
        $this->sub_total = $sub_total;
        $this->tax = $tax;
        $this->total = $total;
    }
}
