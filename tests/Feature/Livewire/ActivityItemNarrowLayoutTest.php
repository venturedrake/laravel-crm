<?php

/*
 * Issue #164. On narrow screens the date badges on task, call, meeting and
 * lunch cards spilled out of their cards. DaisyUI's .badge has a fixed
 * height and no nowrap, so a squeezed badge wrapped its text past its own
 * box. The badge row could not wrap and the title column could not shrink,
 * so the row set the card's minimum width, and on the organization and
 * person pages that widened the whole page.
 *
 * The browser spec (tests/browser/activity-badges-narrow.spec.js) measures
 * the layout. This pins the classes that fix it, and checks that the built
 * CSS has them: hosts only load public/vendor/laravel-crm, so a stale build
 * would quietly undo the fix.
 */

use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Calls\CallItem;
use VentureDrake\LaravelCrm\Livewire\Files\FileItem;
use VentureDrake\LaravelCrm\Livewire\Lunches\LunchItem;
use VentureDrake\LaravelCrm\Livewire\Meetings\MeetingItem;
use VentureDrake\LaravelCrm\Livewire\Notes\NoteItem;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskItem;
use VentureDrake\LaravelCrm\Models\File;
use VentureDrake\LaravelCrm\Models\Person;

beforeEach(function () {
    $this->actingAsUserWithPermissions(collect(['files', 'calls', 'tasks', 'notes', 'meetings', 'lunches'])
        ->flatMap(fn ($type) => ["view crm {$type}", "edit crm {$type}", "delete crm {$type}"])
        ->push('view crm people')
        ->all());
    $this->person = Person::create(['first_name' => 'Narrow Parent']);
});

/**
 * The class lists of the elements an XPath query finds in rendered HTML.
 */
function narrowLayoutClasses(string $html, string $query): array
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

// The card header's left column: the record's title, badges and related link.
const NARROW_TITLE_COLUMN = '//div[contains(concat(" ", normalize-space(@class), " "), " font-bold ") and contains(concat(" ", normalize-space(@class), " "), " text-lg ")]';

it('lets the card header shrink and wrap its text', function (string $component, string $property, Closure $make) {
    $html = Livewire::test($component, [$property => $make($this->person, auth()->user()), 'related' => true])->html();

    $columns = narrowLayoutClasses($html, NARROW_TITLE_COLUMN);
    expect($columns)->toHaveCount(1)
        ->and($columns[0])->toContain('min-w-0', 'flex-1', 'wrap-anywhere');

    $header = narrowLayoutClasses($html, NARROW_TITLE_COLUMN.'/parent::div');
    expect($header[0])->toContain('flex', 'gap-2');

    // The related person or organization link.
    $related = narrowLayoutClasses($html, NARROW_TITLE_COLUMN.'/div[.//a[contains(@href, "/people/")]]');
    expect($related)->toHaveCount(1)
        ->and($related[0])->toContain('flex-wrap', 'min-w-0');
})->with('narrow activity items');

it('wraps the date badges onto new rows, and grows a badge instead of spilling its text', function (string $component, string $property, Closure $make, int $badgeCount) {
    $html = Livewire::test($component, [$property => $make($this->person, auth()->user())])->html();

    $rows = narrowLayoutClasses($html, NARROW_TITLE_COLUMN.'/div[div[contains(concat(" ", normalize-space(@class), " "), " badge ")]]');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toContain('flex', 'flex-wrap');

    $badges = narrowLayoutClasses($html, NARROW_TITLE_COLUMN.'//div[contains(concat(" ", normalize-space(@class), " "), " badge ")]');
    expect($badges)->toHaveCount($badgeCount);
    foreach ($badges as $badge) {
        expect($badge)->toContain('badge-sm', 'h-auto', 'min-h-(--size)', 'leading-tight');
    }
})->with([
    'call' => [CallItem::class, 'call', fn ($person) => $person->calls()->create([
        'name' => 'Narrow call', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ]), 2],
    'task' => [TaskItem::class, 'task', fn ($person) => $person->tasks()->create([
        'name' => 'Narrow task', 'start_at' => '2026-08-08 09:00:00', 'due_at' => '2026-08-09 17:00:00',
    ]), 3],
    'meeting' => [MeetingItem::class, 'meeting', fn ($person) => $person->meetings()->create([
        'name' => 'Narrow meeting', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ]), 2],
    'lunch' => [LunchItem::class, 'lunch', fn ($person) => $person->lunches()->create([
        'name' => 'Narrow lunch', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ]), 2],
]);

it('wraps the task requested by and assigned to line', function () {
    $user = auth()->user();
    $task = $this->person->tasks()->create(['name' => 'Narrow task', 'user_owner_id' => $user->id, 'user_assigned_id' => $user->id]);

    $html = Livewire::test(TaskItem::class, ['task' => $task])->html();

    $rows = narrowLayoutClasses($html, '//div[small/a[contains(@href, "/users/")]]');
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toContain('flex-wrap');
    foreach (narrowLayoutClasses($html, '//small[a[contains(@href, "/users/")]]') as $line) {
        expect($line)->toContain('min-w-0', 'wrap-anywhere');
    }
});

it('ships the narrow layout utilities in the built CSS', function () {
    $root = __DIR__.'/../../../';
    $manifestPath = $root.'public/vendor/laravel-crm/manifest.json';

    expect(is_file($manifestPath))->toBeTrue('no built manifest — run `npm run build`');

    $manifest = json_decode(file_get_contents($manifestPath), true);
    $css = $root.'public/vendor/laravel-crm/'.$manifest['resources/css/app.css']['file'];

    expect(is_file($css))->toBeTrue('manifest points at a missing app stylesheet');

    expect(file_get_contents($css))
        ->toContain('.flex-wrap{')
        ->toContain('.min-w-0{')
        ->toContain('.flex-1{')
        ->toContain('.shrink-0{')
        ->toContain('.h-auto{')
        ->toContain('.min-h-\(--size\){min-height:var(--size)}')
        ->toContain('.py-px{')
        ->toContain('.leading-tight{')
        ->toContain('.gap-y-1{')
        ->toContain('.wrap-anywhere{overflow-wrap:anywhere}');
});

dataset('narrow activity items', [
    'file' => [FileItem::class, 'file', fn ($person) => File::create([
        'fileable_type' => $person->getMorphClass(), 'fileable_id' => $person->id,
        'file' => 'laravel-crm/person/'.$person->id.'/files/invoice_final_v3.pdf', 'name' => 'invoice_final_v3.pdf',
        'filesize' => 6, 'mime' => 'application/pdf', 'disk' => 'local',
    ])],
    'call' => [CallItem::class, 'call', fn ($person) => $person->calls()->create([
        'name' => 'Narrow call', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ])],
    'task' => [TaskItem::class, 'task', fn ($person) => $person->tasks()->create([
        'name' => 'Narrow task', 'start_at' => '2026-08-08 09:00:00',
    ])],
    'note' => [NoteItem::class, 'note', fn ($person, $user) => $person->notes()->create([
        'content' => 'Narrow note', 'user_created_id' => $user->id,
    ])],
    'meeting' => [MeetingItem::class, 'meeting', fn ($person) => $person->meetings()->create([
        'name' => 'Narrow meeting', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ])],
    'lunch' => [LunchItem::class, 'lunch', fn ($person) => $person->lunches()->create([
        'name' => 'Narrow lunch', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ])],
]);
