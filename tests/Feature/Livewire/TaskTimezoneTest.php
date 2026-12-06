<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Dashboard;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskCreate;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskEdit;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Notifications\TaskReminderNotification;

/*
 * Issue #154. Task start/due times are stored as wall-clock time in the CRM timezone
 * (what the datetime-local inputs send). The app timezone here is UTC, the CRM timezone
 * is Australia/Sydney, so every comparison against "now" used to be out by 10-11 hours.
 */

// Render stubs, as in TaskStartAtTest: the task blades need tables TestSchema lacks.
class TimezoneTaskEdit extends TaskEdit
{
    public function render()
    {
        return '<div></div>';
    }
}
class TimezoneTaskCreate extends TaskCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

function rawTaskRow(int $id): object
{
    return DB::table(config('laravel-crm.db_table_prefix').'tasks')->where('id', $id)->first();
}

function insertRawTask(array $attributes): int
{
    return DB::table(config('laravel-crm.db_table_prefix').'tasks')->insertGetId(array_merge([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Raw task',
        'created_at' => '2026-11-01 00:00:00',
        'updated_at' => '2026-11-01 00:00:00',
    ], $attributes));
}

beforeEach(function () {
    expect(config('app.timezone'))->toBe('UTC');

    Notification::fake();

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'timezone'], ['value' => 'Australia/Sydney']);

    $pipeline = Pipeline::create([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Order Pipeline',
        'model' => Order::class,
    ]);

    foreach (['Pending', 'Closed Won'] as $order => $stage) {
        $pipeline->pipelineStages()->create([
            'external_id' => Str::uuid()->toString(),
            'name' => $stage,
            'order' => $order,
        ]);
    }

    $this->user = $this->actingAsUserWithPermissions([
        'view crm tasks', 'create crm tasks', 'edit crm tasks',
    ]);

    // 21:15 on 29 Nov in Sydney (AEDT, +11).
    Carbon::setTestNow(Carbon::parse('2026-11-29 10:15:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a due time in daylight saving time is stored as typed and read as the Sydney instant', function () {
    Livewire::test(TimezoneTaskCreate::class)
        ->set('name', 'Morning call')
        ->set('due_at', '2026-11-30T10:00')
        ->call('save')
        ->assertHasNoErrors();

    $task = Task::where('name', 'Morning call')->firstOrFail();

    expect(rawTaskRow($task->id)->due_at)->toBe('2026-11-30 10:00:00');
    expect($task->due_at->format('Y-m-d H:i'))->toBe('2026-11-30 10:00');
    expect($task->due_at->equalTo(Carbon::parse('2026-11-29 23:00:00', 'UTC')))->toBeTrue();
    expect((int) now()->diffInMinutes($task->due_at))->toBe(12 * 60 + 45);
    expect($task->due_at->diffForHumans())->toBe('12 hours from now');

    Livewire::test(TimezoneTaskEdit::class, ['task' => $task])
        ->assertSet('due_at', '2026-11-30T10:00');
});

test('a due time in standard time uses the +10 offset and round-trips', function () {
    Livewire::test(TimezoneTaskCreate::class)
        ->set('name', 'Winter task')
        ->set('start_at', '2026-06-15T09:00')
        ->set('due_at', '2026-06-15T10:00')
        ->call('save')
        ->assertHasNoErrors();

    $task = Task::where('name', 'Winter task')->firstOrFail();

    expect(rawTaskRow($task->id)->due_at)->toBe('2026-06-15 10:00:00');
    expect($task->due_at->equalTo(Carbon::parse('2026-06-15 00:00:00', 'UTC')))->toBeTrue();
    expect($task->start_at->equalTo(Carbon::parse('2026-06-14 23:00:00', 'UTC')))->toBeTrue();

    Livewire::test(TimezoneTaskEdit::class, ['task' => $task])
        ->assertSet('start_at', '2026-06-15T09:00')
        ->assertSet('due_at', '2026-06-15T10:00')
        ->call('save')
        ->assertHasNoErrors();

    expect(rawTaskRow($task->id)->due_at)->toBe('2026-06-15 10:00:00');
    expect(rawTaskRow($task->id)->start_at)->toBe('2026-06-15 09:00:00');
});

test('start and due dates stay optional', function () {
    Livewire::test(TimezoneTaskCreate::class)
        ->set('name', 'Undated task')
        ->call('save')
        ->assertHasNoErrors();

    $task = Task::where('name', 'Undated task')->firstOrFail();

    expect($task->start_at)->toBeNull();
    expect($task->due_at)->toBeNull();
    expect(rawTaskRow($task->id)->due_at)->toBeNull();

    Livewire::test(TimezoneTaskEdit::class, ['task' => $task])
        ->assertSet('start_at', null)
        ->assertSet('due_at', null)
        ->call('save')
        ->assertHasNoErrors();

    expect($task->fresh()->due_at)->toBeNull();
    expect($task->fresh()->start_at)->toBeNull();
});

test('an existing row keeps its stored value and reads as the Sydney instant', function () {
    $id = insertRawTask(['due_at' => '2026-11-30 10:00:00', 'start_at' => '2026-11-30 09:00:00']);

    $task = Task::findOrFail($id);

    expect($task->due_at->equalTo(Carbon::parse('2026-11-29 23:00:00', 'UTC')))->toBeTrue();

    // An unrelated save must not rewrite the scheduled columns.
    $task->update(['name' => 'Renamed raw task']);

    expect(rawTaskRow($id)->due_at)->toBe('2026-11-30 10:00:00');
    expect(rawTaskRow($id)->start_at)->toBe('2026-11-30 09:00:00');
});

test('writing a UTC Carbon stores the equivalent Sydney wall time', function () {
    $task = Task::create([
        'name' => 'Seeded task',
        'due_at' => Carbon::parse('2026-11-29 23:00:00', 'UTC'),
    ]);

    expect(rawTaskRow($task->id)->due_at)->toBe('2026-11-30 10:00:00');
});

test('a string with an explicit offset is converted, not stored as typed', function () {
    $task = Task::create([
        'name' => 'API task',
        'due_at' => '2026-11-29T23:00:00Z',
    ]);

    expect(rawTaskRow($task->id)->due_at)->toBe('2026-11-30 10:00:00');
});

test('the dashboard compares due times on the CRM clock', function () {
    // 20:00 Sydney today: 1h15m ago. Read as UTC it would be 9h45m in the future.
    $overdue = insertRawTask(['name' => 'Overdue', 'due_at' => '2026-11-29 20:00:00']);
    // 10:00 Sydney tomorrow.
    $upcoming = insertRawTask(['name' => 'Upcoming', 'due_at' => '2026-11-30 10:00:00']);

    $dashboard = new Dashboard;

    expect($dashboard->getOverdueTasksCountProperty())->toBe(1);
    expect($dashboard->getUpcomingTasksProperty()->pluck('id')->all())->toBe([$upcoming]);
    expect($dashboard->getUpcomingTasksProperty()->pluck('id'))->not->toContain($overdue);
});

test('reminders fire on the CRM clock', function () {
    // 21:20 Sydney: five minutes from now, inside the reminder window.
    $due = insertRawTask([
        'name' => 'Due soon',
        'due_at' => '2026-11-29 21:20:00',
        'user_assigned_id' => $this->user->id,
    ]);
    // 10:20 Sydney this morning: only "due soon" if the column is misread as UTC.
    $past = insertRawTask([
        'name' => 'Due this morning',
        'due_at' => '2026-11-29 10:20:00',
        'user_assigned_id' => $this->user->id,
    ]);

    $this->artisan('laravelcrm:reminders')->assertExitCode(0);

    Notification::assertSentTo(
        $this->user,
        TaskReminderNotification::class,
        fn ($notification) => (fn () => $this->task->id)->call($notification) === $due
    );
    Notification::assertSentTimes(TaskReminderNotification::class, 1);

    expect((int) rawTaskRow($due)->reminder_email)->toBe(1);
    expect((int) rawTaskRow($past)->reminder_email)->toBe(0);
});

test('with the CRM timezone set to UTC the stored value is the instant', function () {
    Setting::updateOrCreate(['name' => 'timezone'], ['value' => 'UTC']);

    $task = Task::create(['name' => 'UTC task', 'due_at' => '2026-11-30T10:00']);

    expect(rawTaskRow($task->id)->due_at)->toBe('2026-11-30 10:00:00');
    expect($task->fresh()->due_at->equalTo(Carbon::parse('2026-11-30 10:00:00', 'UTC')))->toBeTrue();
    expect($task->fresh()->due_at->toDateTimeString())->toBe('2026-11-30 10:00:00');
});

test('an invalid CRM timezone falls back to UTC', function () {
    Setting::updateOrCreate(['name' => 'timezone'], ['value' => 'Not/AZone']);

    $task = Task::create(['name' => 'Fallback task', 'due_at' => '2026-11-30T10:00']);

    expect($task->fresh()->due_at->equalTo(Carbon::parse('2026-11-30 10:00:00', 'UTC')))->toBeTrue();
});
