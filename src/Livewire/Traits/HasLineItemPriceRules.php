<?php

namespace VentureDrake\LaravelCrm\Livewire\Traits;

use VentureDrake\LaravelCrm\Http\Rules\CurrencyPrecision;
use VentureDrake\LaravelCrm\Models\Model;
use VentureDrake\LaravelCrm\Support\Money;

/**
 * Server-side rule for the line item unit price input shared by the quote,
 * order, invoice and purchase order forms: an amount the document currency
 * can hold, so whole yen in JPY. ModelProducts shows the same error on the
 * row as the price is typed; this is what refuses the save.
 */
trait HasLineItemPriceRules
{
    /**
     * The document the form's prices are carried over from, when they cannot
     * be edited: the quote an order is made from, the order an invoice is
     * made from. The user could not correct an older fractional price there,
     * so those lines are not checked - unless the currency is changed, when
     * the price is no longer the one that was agreed.
     *
     * Not checking the price does not fix the amount: an order keeps the
     * quote's, but an invoice is billed at the rounded price (see
     * InvoiceService::lineValues()).
     *
     * Matches ModelProducts::pricesReadOnly().
     */
    protected function lineItemPriceSource(): ?Model
    {
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function lineItemPriceRules(): array
    {
        $source = $this->lineItemPriceSource();

        if ($source && Money::sameCurrency($source->currency, $this->currency)) {
            return [];
        }

        return [
            'products.*.unit_price' => [new CurrencyPrecision($this->currency, $source?->currency)],
        ];
    }
}
