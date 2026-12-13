<?php

/*
 * Issue #169. On a 390px screen the person and organization pages were ~533px
 * wide, so the whole page scrolled sideways. Same cause as #165 (the product
 * page): below `lg` the page grid and its two columns had no column template,
 * so each got one implicit `auto` track, whose minimum is the min-content
 * width of its items. Mary's activity tab strip (seven nowrap labels, ~522px)
 * set that minimum, so its own `overflow-x-auto` never got a bounded width to
 * scroll inside and it widened the column and every card in it. The related
 * people and organizations lists had the same bare grid, and Mary's list item
 * is nowrap, so a long related contact's name widened its card too.
 *
 * The browser spec (tests/browser/person-organization-show-narrow.spec.js)
 * measures the layout. This pins the classes that fix it, and checks that the
 * built CSS has them: hosts only load public/vendor/laravel-crm, so a stale
 * build would quietly undo the fix.
 */

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Organizations\OrganizationShow;
use VentureDrake\LaravelCrm\Livewire\People\PersonShow;
use VentureDrake\LaravelCrm\Livewire\RelatedOrganizations;
use VentureDrake\LaravelCrm\Livewire\RelatedPeople;
use VentureDrake\LaravelCrm\Models\Field;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;

/**
 * Gives a person or organization one of each detail that can run long: a
 * phone, an email, an address, two labels and a custom field.
 */
function contactNarrowDetails($model): void
{
    $model->phones()->create(['number' => '+61400000000', 'type' => 'mobile', 'primary' => true]);
    $model->emails()->create(['address' => 'procurement.department.head@narrow-screen-holdings.example.com', 'type' => 'work', 'primary' => true]);
    $model->addresses()->create([
        'external_id' => Str::uuid()->toString(),
        'line1' => 'Level 42, International Towers Sydney', 'line2' => 'Tower Three, 300 Barangaroo Avenue',
        'city' => 'Barangaroo', 'state' => 'NSW', 'code' => '2000', 'country' => 'Australia', 'primary' => true,
    ]);
    foreach (['Enterprise', 'Key account'] as $name) {
        $model->labels()->attach(Label::create(['name' => $name, 'hex' => '05b3a9'])->id);
    }
    $field = Field::firstOrCreate(['name' => 'Procurement portal'], ['type' => 'text']);
    $model->fields()->create(['field_id' => $field->id, 'value' => 'https://procurement.example.test/suppliers/narrow-screen-holdings']);
}

/**
 * The class lists of the elements an XPath query finds in rendered HTML.
 */
function contactNarrowClasses(string $html, string $query): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    libxml_clear_errors();

    $classes = [];
    foreach ((new DOMXPath($document))->query($query) as $element) {
        $classes[] = preg_split('/\s+/', trim($element->getAttribute('class')));
    }

    return $classes;
}

const CONTACT_NARROW_GRID = '//div[contains(concat(" ", normalize-space(@class), " "), " crm-content ")]/div[contains(concat(" ", normalize-space(@class), " "), " lg:grid-cols-2 ")]';

// The Details card: the first card in the left column.
const CONTACT_NARROW_DETAILS = CONTACT_NARROW_GRID.'/div[1]/*[1]';

beforeEach(function () {
    $this->actingAsUser(['crm_access' => 1]);

    $this->person = Person::create(['first_name' => 'Maximilian', 'middle_name' => 'Alexander', 'last_name' => 'Wolverhampton-Cholmondeley', 'description' => 'Narrow screen test']);
    contactNarrowDetails($this->person);

    $this->organization = Organization::create(['name' => 'Narrow Screen Holdings', 'vat_number' => 'GB123456789', 'linkedin' => 'narrow-screen-holdings-international-procurement-division', 'description' => 'Narrow screen test']);
    contactNarrowDetails($this->organization);
});

/**
 * Renders the person or organization show page.
 */
function contactNarrowHtml(string $type): string
{
    return $type === 'person'
        ? Livewire::test(PersonShow::class, ['person' => test()->person])->html()
        : Livewire::test(OrganizationShow::class, ['organization' => test()->organization])->html();
}

dataset('contact show pages', [
    // Eleven person details plus the custom field.
    'person' => ['person', 12],
    // Fourteen organization details plus the custom field.
    'organization' => ['organization', 15],
]);

it('gives the page grid and both columns a shrinkable single column below lg', function (string $type) {
    $html = contactNarrowHtml($type);

    $grid = contactNarrowClasses($html, CONTACT_NARROW_GRID);
    expect($grid)->toHaveCount(1)
        ->and($grid[0])->toContain('grid', 'grid-cols-1', 'lg:grid-cols-2');

    $columns = contactNarrowClasses($html, CONTACT_NARROW_GRID.'/div');
    expect($columns)->toHaveCount(2);
    foreach ($columns as $column) {
        expect($column)->toContain('grid', 'grid-cols-1', 'min-w-0');
    }
})->with('contact show pages');

it('lets long detail and custom field values wrap', function (string $type, int $count) {
    $html = contactNarrowHtml($type);

    expect($html)
        ->toContain('procurement.department.head@narrow-screen-holdings.example.com')
        ->toContain('Tower Three, 300 Barangaroo Avenue')
        ->toContain('https://procurement.example.test/suppliers/narrow-screen-holdings');

    $values = contactNarrowClasses($html, CONTACT_NARROW_DETAILS.'//div[contains(concat(" ", normalize-space(@class), " "), " flex-row ")][strong]/span');
    expect($values)->toHaveCount($count);
    foreach ($values as $value) {
        expect($value)->toContain('min-w-0', 'wrap-anywhere');
    }
})->with('contact show pages');

it('lets a long name wrap in the header', function (string $type) {
    $header = contactNarrowClasses(contactNarrowHtml($type), '//div[contains(concat(" ", normalize-space(@class), " "), " crm-content ")]/div[1]');
    expect($header[0])->toContain('wrap-anywhere');
})->with('contact show pages');

it('lets a long related contact name wrap beside its remove button', function (string $component, string $name) {
    // Each record is the other's related contact, as RelatedPeople saves it.
    $this->organization->contacts()->create(['entityable_type' => $this->person->getMorphClass(), 'entityable_id' => $this->person->id]);
    $this->person->contacts()->create(['entityable_type' => $this->organization->getMorphClass(), 'entityable_id' => $this->organization->id]);
    $model = $component === RelatedPeople::class ? $this->organization : $this->person;

    $html = Livewire::test($component, ['model' => $model])->assertSee($name)->html();

    $list = contactNarrowClasses($html, '//div[contains(concat(" ", normalize-space(@class), " "), " gap-y-5 ")][.//a[contains(@class, "link-primary")]]');
    expect($list)->toHaveCount(1)
        ->and($list[0])->toContain('grid', 'grid-cols-1');

    $row = '//div[contains(concat(" ", normalize-space(@class), " "), " justify-between ")][.//a[contains(@class, "link-primary")]]';
    expect(contactNarrowClasses($html, $row.'/div[1]')[0])->toContain('min-w-0')
        ->and(contactNarrowClasses($html, $row.'/div[1]/a')[0])->toContain('min-w-0', 'text-wrap', 'wrap-anywhere')
        ->and(contactNarrowClasses($html, $row.'/div[2]')[0])->toContain('shrink-0');
})->with([
    'related people' => [RelatedPeople::class, 'Wolverhampton-Cholmondeley'],
    'related organizations' => [RelatedOrganizations::class, 'Narrow Screen Holdings'],
]);

it('ships the person and organization page layout utilities in the built CSS', function () {
    $root = __DIR__.'/../../../';
    $manifestPath = $root.'public/vendor/laravel-crm/manifest.json';

    expect(is_file($manifestPath))->toBeTrue('no built manifest — run `npm run build`');

    $manifest = json_decode(file_get_contents($manifestPath), true);
    $css = $root.'public/vendor/laravel-crm/'.$manifest['resources/css/app.css']['file'];

    expect(is_file($css))->toBeTrue('manifest points at a missing app stylesheet');

    expect(file_get_contents($css))
        ->toContain('.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))}')
        ->toContain('.lg\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}')
        ->toContain('.min-w-0{')
        ->toContain('.shrink-0{flex-shrink:0}')
        ->toContain('.text-wrap{text-wrap:wrap}')
        ->toContain('.wrap-anywhere{overflow-wrap:anywhere}');
});
