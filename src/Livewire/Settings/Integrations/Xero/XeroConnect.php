<?php

namespace VentureDrake\LaravelCrm\Livewire\Settings\Integrations\Xero;

use Dcblogdev\Xero\Facades\Xero;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Support\XeroIntegration;

class XeroConnect extends Component
{
    use AuthorizesRequests;
    use Toast;

    public $tenantName;

    /** Whether the suggested dcblogdev/laravel-xero package is present at all. */
    public $installed = false;

    public $invoices;

    public $contacts;

    public $setting_contacts;

    public $setting_products;

    public $setting_quotes;

    public $setting_invoices;

    public $setting_purchase_orders;

    /**
     * {@inheritDoc}
     *
     * @return void
     */
    public function mount()
    {
        $this->installed = XeroIntegration::installed();

        if (XeroIntegration::connected()) {
            $this->tenantName = Xero::getTenantName();
            /*$this->invoices = Xero::invoices()->get();
            $this->contacts = Xero::contacts()->get();*/

            $this->setting_contacts = $this->trueFalse(Setting::where('name', 'xero_contacts')->first()->value ?? 0);
            $this->setting_products = $this->trueFalse(Setting::where('name', 'xero_products')->first()->value ?? 0);
            $this->setting_quotes = $this->trueFalse(Setting::where('name', 'xero_quotes')->first()->value ?? 0);
            // These two decide whether a new invoice or purchase order is
            // pushed to Xero, and one never saved counts as on - as
            // XeroDocumentPush::appliesTo() reads it.
            $this->setting_invoices = $this->trueFalse(Setting::where('name', 'xero_invoices')->first()->value ?? 1);
            $this->setting_purchase_orders = $this->trueFalse(Setting::where('name', 'xero_purchase_orders')->first()->value ?? 1);
        }
    }

    public function updateSettings()
    {
        $this->authorize('update', Setting::class);

        Setting::updateOrCreate([
            'name' => 'xero_contacts',
        ], [
            'value' => $this->setting_contacts,
        ]);

        Setting::updateOrCreate([
            'name' => 'xero_products',
        ], [
            'value' => $this->setting_products,
        ]);

        Setting::updateOrCreate([
            'name' => 'xero_quotes',
        ], [
            'value' => $this->setting_quotes,
        ]);

        Setting::updateOrCreate([
            'name' => 'xero_invoices',
        ], [
            'value' => $this->setting_invoices,
        ]);

        Setting::updateOrCreate([
            'name' => 'xero_purchase_orders',
        ], [
            'value' => $this->setting_purchase_orders,
        ]);

        $this->success(ucfirst(__('laravel-crm::lang.settings_updated')));
    }

    protected function trueFalse($value)
    {
        if ($value == 1) {
            return true;
        } else {
            return false;
        }
    }

    public function render()
    {
        return view('laravel-crm::livewire.settings.integrations.xero.xero-connect')
            ->layout('laravel-crm::layouts.app');
    }
}
