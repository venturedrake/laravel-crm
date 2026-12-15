<?php

use Money\Currency;
use VentureDrake\LaravelCrm\Support\Money;

if (! function_exists('crm_money')) {
    /**
     * A Money object for a stored CRM amount, for display.
     *
     * Every CRM amount is stored as the amount x 100, whatever the currency.
     * money() reads an integer in the currency's own minor units instead, so
     * money(22000, 'JPY') shows ¥22,000 and money(22000, 'KWD') KWD 22.000
     * for what is 220 in both. Use this on any stored amount.
     *
     * @param  int|string|null  $amount  The stored amount (x 100)
     * @param  Currency|string|null  $currency
     */
    function crm_money($amount = null, $currency = null): Cknow\Money\Money
    {
        return Money::format($amount, $currency);
    }
}
