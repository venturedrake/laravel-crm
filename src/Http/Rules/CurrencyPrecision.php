<?php

namespace VentureDrake\LaravelCrm\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use VentureDrake\LaravelCrm\Support\Money;

/**
 * Reject a price the currency cannot hold, such as 18.49 yen, or the CRM
 * cannot store, such as 3.456 dinar: amounts are kept to 2 decimals.
 *
 * Stored as typed but charged at the rounded price, a yen line no longer
 * matched its own amount, and the quote could not be sent or accepted. A dinar
 * price was rounded without a word. Currencies with 2 decimals are not
 * affected. A blank price passes, and so does one that is not a number or
 * string at all: the format rules report those.
 */
class CurrencyPrecision implements ValidationRule
{
    /**
     * @param  string|null  $carriedOverFrom  the currency of the document the prices come from, when
     *                                        they cannot be edited: the way out is to change it back
     */
    public function __construct(protected ?string $currency, protected ?string $carriedOverFrom = null) {}

    /**
     * The rule for an amount that may be a fraction of a yen - a payment of an
     * older yen balance, a product price - but still has to be one the CRM can
     * store: only a currency with more than 2 decimals is checked.
     *
     * @return array<int, self>
     */
    public static function storedOnly(?string $currency): array
    {
        return Money::inputDecimals($currency) > Money::STORED_DECIMALS ? [new self($currency)] : [];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_scalar($value) && ! Money::fitsCurrency($value, $this->currency)) {
            $fail(static::message($this->currency, $this->carriedOverFrom));
        }
    }

    public static function message(?string $currency, ?string $carriedOverFrom = null): string
    {
        if (Money::inputDecimals($currency) > Money::STORED_DECIMALS) {
            return ucfirst(__('laravel-crm::lang.currency_max_decimals', [
                'currency' => strtoupper((string) $currency),
                'decimals' => Money::STORED_DECIMALS,
            ]));
        }

        if ($carriedOverFrom) {
            return ucfirst(__('laravel-crm::lang.currency_has_no_decimals_carried_over', [
                'currency' => strtoupper((string) $currency),
                'source' => strtoupper($carriedOverFrom),
            ]));
        }

        return ucfirst(__('laravel-crm::lang.currency_has_no_decimals', [
            'currency' => strtoupper((string) $currency),
        ]));
    }
}
