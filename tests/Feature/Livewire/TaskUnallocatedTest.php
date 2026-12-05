<?php

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskCreate;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskEdit;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskItem;
use VentureDrake\LaravelCrm\Livewire\Tasks\TaskRelated;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\Task;
use VentureDrake\LaravelCrm\Services\TaskService;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

/**
 * "Unallocated" in the user selects is the sentinel id 0 (#158). The user columns are foreign
 * keys to users.id, so every save path has to store null for it. TestSchema has no foreign
 * keys, so these assert the stored value rather than the absence of a constraint violation.
 *
 * Render-stub subclasses: the task blades reach for tables the minimal TestSchema does not
 * ship. Overriding only render() leaves the real action methods and their rules intact.
 */
class UnallocatedTaskRelated extends TaskRelated
{
    public function render()
    {
        return '<div></div>';
    }
}
class UnallocatedTaskItem extends TaskItem
{
    public function render()
    {
        return '<div></div>';
    }
}
class UnallocatedTaskEdit extends TaskEdit
{
    public function render()
    {
        return '<div></div>';
    }
}
class UnallocatedTaskCreate extends TaskCreate
{
    public function render()
    {
        return '<div></div>';
    }
}

beforeEach(function () {
    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);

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
});

test('creating a task assigned to Unallocated stores a null assignee', function ($unallocated) {
    Livewire::test(UnallocatedTaskCreate::class)
        ->set('name', 'Unassigned task')
        ->set('user_assigned_id', $unallocated)
        ->call('save')
        ->assertHasNoErrors();

    $task = Task::where('name', 'Unassigned task')->firstOrFail();

    expect($task->user_assigned_id)->toBeNull();
    expect($task->user_owner_id)->toBe($this->user->id);
})->with([
    'integer' => [0],
    'string from the select' => ['0'],
]);

test('creating a task owned by Unallocated stores a null owner', function () {
    Livewire::test(UnallocatedTaskCreate::class)
        ->set('name', 'Ownerless task')
        ->set('user_owner_id', '0')
        ->call('save')
        ->assertHasNoErrors();

    $task = Task::where('name', 'Ownerless task')->firstOrFail();

    expect($task->user_owner_id)->toBeNull();
    expect($task->user_assigned_id)->toBe($this->user->id);
});

test('creating a task with an unknown user fails validation', function () {
    Livewire::test(UnallocatedTaskCreate::class)
        ->set('name', 'Ghost task')
        ->set('user_assigned_id', 999999)
        ->call('save')
        ->assertHasErrors(['user_assigned_id']);

    expect(Task::where('name', 'Ghost task')->exists())->toBeFalse();
});

test('editing an assigned task to Unallocated clears the assignee', function () {
    $task = Task::create([
        'name' => 'Assigned task',
        'user_owner_id' => $this->user->id,
        'user_assigned_id' => $this->user->id,
    ]);

    Livewire::test(UnallocatedTaskEdit::class, ['task' => $task])
        ->set('user_assigned_id', '0')
        ->call('save')
        ->assertHasNoErrors();

    $task->refresh();

    expect($task->user_assigned_id)->toBeNull();
    expect($task->user_owner_id)->toBe($this->user->id);
});

test('editing a task to another user updates the assignee', function () {
    $other = User::forceCreate([
        'name' => 'Other User',
        'email' => 'other@example.com',
        'password' => bcrypt('password'),
    ]);

    $task = Task::create(['name' => 'Unassigned task']);

    Livewire::test(UnallocatedTaskEdit::class, ['task' => $task])
        ->set('user_assigned_id', (string) $other->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($task->fresh()->user_assigned_id)->toBe($other->id);
});

test('editing a task with an unknown user fails validation', function () {
    $task = Task::create([
        'name' => 'Assigned task',
        'user_assigned_id' => $this->user->id,
    ]);

    Livewire::test(UnallocatedTaskEdit::class, ['task' => $task])
        ->set('user_assigned_id', 999999)
        ->call('save')
        ->assertHasErrors(['user_assigned_id']);

    expect($task->fresh()->user_assigned_id)->toBe($this->user->id);
});

test('the edit page shows Unallocated for a task with no assignee or owner', function () {
    $task = Task::create(['name' => 'Unassigned task']);

    Livewire::test(UnallocatedTaskEdit::class, ['task' => $task])
        ->assertSet('user_assigned_id', 0, true)
        ->assertSet('user_owner_id', 0, true);
});

test('a task added to a record as Unallocated stores a null assignee', function () {
    $order = Order::create(['currency' => 'USD']);

    Livewire::test(UnallocatedTaskRelated::class, ['model' => $order])
        ->set('name', 'Pack the order')
        ->set('user_assigned_id', '0')
        ->call('save')
        ->assertHasNoErrors();

    $task = $order->tasks()->firstOrFail();

    expect($task->user_assigned_id)->toBeNull();
    expect($task->user_owner_id)->toBe($this->user->id);
});

test('a task added to a record with an unknown user fails validation', function () {
    $order = Order::create(['currency' => 'USD']);

    Livewire::test(UnallocatedTaskRelated::class, ['model' => $order])
        ->set('name', 'Pack the order')
        ->set('user_assigned_id', 999999)
        ->call('save')
        ->assertHasErrors(['user_assigned_id']);

    expect($order->tasks()->count())->toBe(0);
});

test('the inline card editor stores Unallocated as a null assignee', function () {
    $task = Task::create([
        'name' => 'Assigned task',
        'user_owner_id' => $this->user->id,
        'user_assigned_id' => $this->user->id,
    ]);

    Livewire::test(UnallocatedTaskItem::class, ['task' => $task])
        ->call('edit')
        ->set('user_assigned_id', '0')
        ->call('update')
        ->assertHasNoErrors();

    $task->refresh();

    expect($task->user_assigned_id)->toBeNull();
    expect($task->user_owner_id)->toBe($this->user->id);
});

test('the inline card editor rejects an unknown user', function () {
    $task = Task::create([
        'name' => 'Assigned task',
        'user_assigned_id' => $this->user->id,
    ]);

    Livewire::test(UnallocatedTaskItem::class, ['task' => $task])
        ->call('edit')
        ->set('user_assigned_id', 999999)
        ->call('update')
        ->assertHasErrors(['user_assigned_id']);

    expect($task->fresh()->user_assigned_id)->toBe($this->user->id);
});

test('the inline card editor shows Unallocated for an unassigned task', function () {
    $task = Task::create(['name' => 'Unassigned task']);

    Livewire::test(UnallocatedTaskItem::class, ['task' => $task])
        ->assertSet('user_assigned_id', 0, true)
        ->assertSet('user_owner_id', 0, true);
});

test('the service stores Unallocated as null when called directly', function () {
    $task = app(TaskService::class)->create(new Request([
        'name' => 'Serviced task',
        'user_owner_id' => 0,
        'user_assigned_id' => '0',
    ]));

    expect($task->fresh()->user_owner_id)->toBeNull();
    expect($task->fresh()->user_assigned_id)->toBeNull();

    app(TaskService::class)->update(new Request([
        'name' => 'Serviced task',
        'user_owner_id' => $this->user->id,
        'user_assigned_id' => 0,
    ]), $task);

    expect($task->fresh()->user_owner_id)->toBe($this->user->id);
    expect($task->fresh()->user_assigned_id)->toBeNull();
});
