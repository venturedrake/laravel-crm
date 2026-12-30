<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\LaravelCrmServiceProvider;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleCreate;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleEdit;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleIndex;
use VentureDrake\LaravelCrm\Livewire\Settings\Permissions\RoleShow;
use VentureDrake\LaravelCrm\Livewire\Users\UserEdit;
use VentureDrake\LaravelCrm\Livewire\Users\UserIndex;
use VentureDrake\LaravelCrm\Mail\ChatRequestInitiated;
use VentureDrake\LaravelCrm\Models\ChatConversation;
use VentureDrake\LaravelCrm\Models\ChatMessage;
use VentureDrake\LaravelCrm\Models\ChatVisitor;
use VentureDrake\LaravelCrm\Models\ChatWidget;
use VentureDrake\LaravelCrm\Models\Role;
use VentureDrake\LaravelCrm\Services\ChatService;
use VentureDrake\LaravelCrm\Tests\Stubs\HostTeam;
use VentureDrake\LaravelCrm\Tests\Stubs\UserWithSpatieRoles;

/** Without Jetstream's allTeams(), so only the current team is known. */
class UserOfOneTeam extends UserWithSpatieRoles
{
    public function allTeams()
    {
        return [$this->currentTeam];
    }

    public function getMorphClass()
    {
        return UserWithSpatieRoles::class;
    }
}

/*
 * LARAVEL_CRM_TEAMS on, and permission.teams off in a config/permission.php of
 * the host's own. The roles table has no team_id then.
 */
beforeEach(function () {
    config(['auth.providers.users.model' => UserOfOneTeam::class]);
    $this->installCrm();
    app()->register(LaravelCrmServiceProvider::class, true);
    config(['laravel-crm.teams' => true, 'laravel-crm.host_team_model' => HostTeam::class]);

    $this->acme = $this->createTeam('Acme');
    $this->globex = $this->createTeam('Globex');
    $this->ann = $this->createMember($this->acme);
    $this->ann->assignRole(Role::where('name', 'Owner')->first());
    $this->actingAs($this->ann->fresh());
});

afterEach(fn () => Model::preventAccessingMissingAttributes(false));

test('the user and role pages work, and no role can be given', function () {
    expect(Schema::hasColumn('roles', 'team_id'))->toBeFalse();
    DB::enableQueryLog();
    // As an application with Model::shouldBeStrict() has it.
    Model::preventAccessingMissingAttributes();
    $manager = Role::where('name', 'Manager')->first();

    Livewire::test(UserIndex::class)->assertOk();
    Livewire::test(RoleIndex::class)->assertOk()->assertSee('Manager');
    Livewire::test(RoleCreate::class)->assertOk();
    Livewire::test(RoleShow::class, ['role' => $manager])->assertOk();
    Livewire::test(RoleEdit::class, ['role' => $manager])->assertOk();
    Livewire::test(UserEdit::class, ['user' => $this->ann])->assertOk();

    // SQLite reads a missing column in double quotes as text. MySQL refuses it.
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($sql) => str_contains($sql, 'from "roles"') && str_contains($sql, 'team_id')))->toBe([]);

    expect(auth()->user()->can('view', Role::where('name', 'Manager')->first()))->toBeTrue()
        ->and(Role::assignableBy()->count())->toBe(0);
});

test('chat emails go to the Owners who belong to the team', function (bool $namedWithDatabase) {
    Mail::fake();

    $bob = $this->createMember($this->globex, name: 'Bob');
    $bob->assignRole(Role::where('name', 'Owner')->first());
    $widget = ChatWidget::create(['name' => 'Site', 'team_id' => $this->acme]);
    $visitor = ChatVisitor::create(['chat_widget_id' => $widget->id, 'team_id' => $this->acme]);
    $conversation = ChatConversation::create(['chat_widget_id' => $widget->id, 'chat_visitor_id' => $visitor->id, 'team_id' => $this->acme]);
    $message = ChatMessage::create(['chat_conversation_id' => $conversation->id, 'team_id' => $this->acme, 'sender_type' => 'visitor', 'body' => 'Hi']);

    if ($namedWithDatabase) {
        config(['permission.table_names.roles' => 'main.roles', 'permission.table_names.model_has_roles' => 'main.model_has_roles']);

        // Laravel 11 looks for a table called `main.roles`, and finds none.
        Schema::swap(new class(Schema::getFacadeRoot())
        {
            public function __construct(private object $schema) {}

            public function __call(string $method, array $arguments)
            {
                return str_contains($arguments[0] ?? '', '.') ? false : $this->schema->{$method}(...$arguments);
            }
        });
    }

    app(ChatService::class)->notifyOwnersChatRequest($conversation, $message);

    Mail::assertSent(ChatRequestInitiated::class, 1);
    Mail::assertSent(ChatRequestInitiated::class, fn ($sent) => $sent->hasTo($this->ann->email));
})->with(['tables as usual' => false, 'tables named with their database on Laravel 11' => true]);
