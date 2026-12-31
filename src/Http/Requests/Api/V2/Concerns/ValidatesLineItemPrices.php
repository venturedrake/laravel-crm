<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2\Concerns;

use VentureDrake\LaravelCrm\Http\Rules\CurrencyPrecision;

/**
 * Rejects a line item `unit_price` the document currency cannot hold, such as
 * 18.49 in JPY.
 */
trait ValidatesLineItemPrices
{
    /**
     * @param  string|null  $record  the route parameter holding the record being updated, whose
     *                               currency counts when the request leaves it out
     */
    protected function lineItemUnitPriceRules(?string $record = null): array
    {
        return ['required', 'numeric', 'min:0', new CurrencyPrecision($this->documentCurrency($record))];
    }

    /**
     * The currency the document will be saved in, taken as the controllers'
     * buildPayload() takes it: the request's, else the record's, else USD.
     */
    private function documentCurrency(?string $record): ?string
    {
        $existing = $record ? $this->route($record) : null;
        $currency = $this->input('currency', is_object($existing) ? $existing->currency : null) ?: 'USD';

        // Anything but a string is reported by the currency's own rule.
        return is_string($currency) ? $currency : null;
    }
}
