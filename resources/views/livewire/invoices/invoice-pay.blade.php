<div class="text-left">
    {{-- Hidden once nothing is left to pay. The parent list also re-renders on refreshInvoice and drops this component, but hiding it here does not depend on that. --}}
    @if(! $invoice->fully_paid_at && $amount_due > 0)
    <x-mary-button wire:click="openPay" class="btn-sm btn-success text-white"  label="{{ ucfirst(__('laravel-crm::lang.pay')) }}" />

    <x-mary-drawer
            wire:model="showPayInvoice"
            title="{{ ucfirst(__('laravel-crm::lang.pay_invoice')) }}"
            separator
            with-close-button
            close-on-escape
            class="w-11/12 lg:w-1/4"
            right
    >
        <x-mary-form wire:submit="pay">
            <div class="space-y-3">
                <x-mary-input wire:model="amount" label="{{ ucfirst(__('laravel-crm::lang.amount')) }}" prefix="$" data-decimals="{{ \VentureDrake\LaravelCrm\Support\Money::inputDecimals($invoice->currency) }}" x-mask:dynamic="$money($input, '.', ',', $el.dataset.decimals)" x-on:keyup="$el.dispatchEvent(new Event('input'))" />
            </div>

            <x-slot:actions>
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" @click="$wire.showPayInvoice = false" />
                <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.pay')) }}" class="btn-primary" type="submit" spinner="pay" />
            </x-slot:actions>
        </x-mary-form>
    </x-mary-drawer>
    @endif
</div>
