<?php

namespace VentureDrake\LaravelCrm\View\Components;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * The Xero logo shown next to records linked to Xero.
 *
 * Sized with classes rather than a height attribute: Tailwind's preflight sets
 * `img { height: auto; max-width: 100% }`, which overrides the attribute and lets
 * a narrow table column shrink the icon to a dot. Pass `class="size-8"` for the
 * larger variant; it replaces the default `size-5`.
 */
class XeroIcon extends Component
{
    public function render(): View|Closure|string
    {
        return view('laravel-crm::components.xero-icon');
    }
}
