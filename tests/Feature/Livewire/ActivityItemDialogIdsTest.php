<?php

/*
 * Issue #161. Activity tabs render the same record twice: once in the
 * Activity tab and once in the record's own tab, and a pinned note a third
 * time. Each item's delete dialog was named only by the record ID and opened
 * through the browser's named-element global, so two copies on one page
 * turned that global into an HTMLCollection and `showModal()` threw. Each
 * mounted instance now owns its dialog ID and opens it by explicit lookup.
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
        ->flatMap(fn ($type) => ["view crm {$type}", "delete crm {$type}"])
        ->push('view crm people')
        ->all());
    $this->person = Person::create(['first_name' => 'Dialog Parent']);
});

/**
 * The dialog ID and the ID the Delete menu item looks up, from one render.
 */
function deleteDialogIds(string $html, string $prefix): array
{
    preg_match_all('/<dialog id="('.$prefix.'[^"]+)"/', $html, $dialogs);
    preg_match_all('/getElementById\(&#039;('.$prefix.'[^&]+)&#039;\)\.showModal\(\)|getElementById\(\'('.$prefix.'[^\']+)\'\)\.showModal\(\)/', $html, $triggers);

    return [$dialogs[1], array_values(array_filter(array_merge($triggers[1], $triggers[2])))];
}

it('gives each mounted copy of an item its own delete dialog', function (string $component, string $property, string $prefix, Closure $make) {
    $record = $make($this->person, auth()->user());

    $first = Livewire::test($component, [$property => $record])->html();
    $second = Livewire::test($component, [$property => $record])->html();

    [$firstDialogs, $firstTriggers] = deleteDialogIds($first, $prefix);
    [$secondDialogs, $secondTriggers] = deleteDialogIds($second, $prefix);

    expect($firstDialogs)->toHaveCount(1)
        ->and($secondDialogs)->toHaveCount(1)
        ->and($firstDialogs[0])->toStartWith($prefix.$record->id.'-')
        ->and($firstDialogs[0])->not->toBe($secondDialogs[0])
        ->and($firstTriggers)->toBe($firstDialogs)
        ->and($secondTriggers)->toBe($secondDialogs)
        // The named-element global is what broke; nothing may call it.
        ->and($first)->not->toContain('onclick="'.$prefix)
        ->and($second)->not->toContain('onclick="'.$prefix);
})->with([
    'file' => [FileItem::class, 'file', 'modalDeleteFileItem', fn ($person) => File::create([
        'fileable_type' => $person->getMorphClass(), 'fileable_id' => $person->id,
        'file' => 'laravel-crm/person/'.$person->id.'/files/alpha.txt', 'name' => 'alpha.txt',
        'filesize' => 6, 'mime' => 'text/plain', 'disk' => 'local',
    ])],
    'call' => [CallItem::class, 'call', 'modalDeleteCallItem', fn ($person) => $person->calls()->create([
        'name' => 'Dialog call', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ])],
    'task' => [TaskItem::class, 'task', 'modalDeleteTaskItem', fn ($person) => $person->tasks()->create([
        'name' => 'Dialog task', 'start_at' => '2026-08-08 09:00:00',
    ])],
    'note' => [NoteItem::class, 'note', 'modalDeleteNoteItem', fn ($person, $user) => $person->notes()->create([
        'content' => 'Dialog note', 'pinned' => 1, 'user_created_id' => $user->id,
    ])],
    'meeting' => [MeetingItem::class, 'meeting', 'modalDeleteMeetingItem', fn ($person) => $person->meetings()->create([
        'name' => 'Dialog meeting', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ])],
    'lunch' => [LunchItem::class, 'lunch', 'modalDeleteLunchItem', fn ($person) => $person->lunches()->create([
        'name' => 'Dialog lunch', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:00:00',
    ])],
]);
