<?php

namespace VentureDrake\LaravelCrm\Http\Requests\Api\V2\Concerns;

use VentureDrake\LaravelCrm\Http\Rules\CurrencyPrecision;
use VentureDrake\LaravelCrm\Models\Product;

/**
 * Rejects a product or variation `unit_price` with more decimals than the CRM
 * stores, such as 3.456 in KWD. A currency with 2 decimals or fewer is not
 * checked: its price is rounded to 2 decimals, as before.
 */
trait ValidatesProductPrices
{
    protected function productUnitPriceRules(): array
    {
        return $this->unitPriceRulesFor(
            // As ProductService::update() does: an existing price keeps its
            // currency, whatever the request says.
            $this->routeProduct()?->getPrimaryPrice()?->currency ?: ($this->input('currency') ?: 'USD')
        );
    }

    protected function variationUnitPriceRules(): array
    {
        return $this->unitPriceRulesFor(
            // As ProductService::setVariationPrice() does.
            $this->input('currency')
                ?: $this->routeProduct()?->getPrimaryPrice()?->currency
                ?: (app('laravel-crm.settings')->get('currency') ?? 'USD')
        );
    }

    private function unitPriceRulesFor(mixed $currency): array
    {
        return [
            'nullable', 'numeric', 'min:0',
            // Anything but a string is reported by the currency's own rule.
            ...CurrencyPrecision::storedOnly(is_string($currency) ? $currency : null),
        ];
    }

    private function routeProduct(): ?Product
    {
        $product = $this->route('product');

        return $product instanceof Product ? $product : null;
    }
}
