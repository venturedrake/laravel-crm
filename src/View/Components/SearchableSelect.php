<?php

namespace VentureDrake\LaravelCrm\View\Components;

use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * A single select whose options can be searched by typing, for long fixed
 * lists such as countries and currencies. The search runs in the browser, so
 * the Livewire component needs nothing but the property it is bound to.
 */
class SearchableSelect extends Component
{
    /**
     * @param  array<int, array{id: string, name: string}>  $options
     * @param  string|null  $id  Derived from the bound property when left out
     */
    public function __construct(
        public array $options,
        public ?string $label = null,
        public ?string $id = null,
    ) {}

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        return view('laravel-crm::components.searchable-select');
    }
}
