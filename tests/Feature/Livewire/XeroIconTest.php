<?php

use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationIndex;
use VentureDrake\LaravelCrm\Livewire\Products\ProductIndex;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\XeroContact;
use VentureDrake\LaravelCrm\Models\XeroItem;

/*
 * Tailwind v4's preflight sets `img { height: auto; max-width: 100% }`. That
 * overrides a `height="20"` attribute, and in the index tables' unlabelled Xero
 * column it let the icon shrink to a ~7px dot. <x-crm-xero-icon> sizes itself
 * with classes preflight can't override, so the icon keeps its size.
 */

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);
});

/**
 * Count of the Xero icons in some HTML that carry the classes that keep them sized.
 */
function sizedXeroIcons(string $html): int
{
    return preg_match_all('/<img[^>]*xero-icon\.png[^>]*class="[^"]*\bmax-w-none\b[^"]*\bsize-\d+\b[^"]*"/', $html);
}

test('the products index shows a sized xero icon only on products linked to xero', function () {
    $linked = Product::create(['name' => 'Linked engine']);
    XeroItem::create(['product_id' => $linked->id, 'xero_id' => 'xero-1']);
    Product::create(['name' => 'Unlinked engine']);

    $html = Livewire::test(ProductIndex::class)->html();

    expect($html)->toContain('Linked engine')->toContain('Unlinked engine')
        ->and(substr_count($html, 'xero-icon.png'))->toBe(1)
        ->and(sizedXeroIcons($html))->toBe(1);
});

test('the organizations index shows a sized xero icon only on organizations linked to xero', function () {
    $linked = Organization::create(['name' => 'Linked engines']);
    XeroContact::create(['organization_id' => $linked->id, 'xero_id' => 'xero-1']);
    Organization::create(['name' => 'Unlinked engines']);

    $html = Livewire::test(OrganizationIndex::class)->html();

    expect($html)->toContain('Linked engines')->toContain('Unlinked engines')
        ->and(substr_count($html, 'xero-icon.png'))->toBe(1)
        ->and(sizedXeroIcons($html))->toBe(1);
});

test('the xero icon defaults to size-5 and a size class replaces the default', function () {
    $default = Blade::render('<x-crm-xero-icon />');
    $large = Blade::render('<x-crm-xero-icon class="size-8" />');

    expect($default)->toContain('size-5')->toContain(asset('vendor/laravel-crm/img/xero-icon.png'))
        ->and($large)->toContain('size-8')->not->toContain('size-5');
});
