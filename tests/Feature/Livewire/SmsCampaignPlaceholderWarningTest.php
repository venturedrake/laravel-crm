<?php

use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Jobs\MaterialiseSmsCampaignRecipients;
use VentureDrake\LaravelCrm\Livewire\SmsCampaigns\SmsCampaignCreate;
use VentureDrake\LaravelCrm\Livewire\SmsCampaigns\SmsCampaignEdit;
use VentureDrake\LaravelCrm\Livewire\SmsCampaigns\SmsCampaignShow;
use VentureDrake\LaravelCrm\Livewire\SmsTemplates\SmsTemplateCreate;
use VentureDrake\LaravelCrm\Livewire\SmsTemplates\SmsTemplateEdit;
use VentureDrake\LaravelCrm\Livewire\SmsTemplates\SmsTemplateShow;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Models\SmsTemplate;

const SMS_LEGACY_BODY = 'Hi {{first_name}}, your order #{{order_id}} has been dispatched. Reply STOP to unsubscribe.';

function smsPlaceholderWarning(string $placeholders = '{{order_id}}'): string
{
    return __('laravel-crm::lang.sms_unsupported_placeholders', ['placeholders' => $placeholders]);
}

function smsCreateForm(string $body = SMS_LEGACY_BODY)
{
    return Livewire::test(SmsCampaignCreate::class)->set('name', 'Dispatch')->set('body', $body);
}

beforeEach(function () {
    Queue::fake();

    $this->actingAsUserWithPermissions([
        'view crm sms-campaigns', 'create crm sms-campaigns', 'edit crm sms-campaigns',
        'view crm sms-templates', 'create crm sms-templates', 'edit crm sms-templates',
    ]);
});

it('asks before it sends unsupported placeholders', function () {
    $component = smsCreateForm()
        ->call('save')
        ->assertHasErrors('body')
        ->assertSet('confirmingPlaceholders', true)
        ->assertNoRedirect();

    expect($component->errors()->first('body'))->toBe(smsPlaceholderWarning())
        ->and(SmsCampaign::count())->toBe(0);
    Queue::assertNothingPushed();

    $component->call('sendAnyway')->assertHasNoErrors()->assertRedirect();

    expect(SmsCampaign::sole()->status)->toBe('scheduled')
        ->and(SmsCampaign::sole()->body)->toBe(SMS_LEGACY_BODY);
    Queue::assertPushed(MaterialiseSmsCampaignRecipients::class, 1);
});

it('clears the error when the dialog is closed, and asks again on the next save', function () {
    smsCreateForm()
        ->call('save')
        ->set('confirmingPlaceholders', false)
        ->assertHasNoErrors()
        ->assertSee(smsPlaceholderWarning())
        ->call('save')
        ->assertHasErrors('body')
        ->assertSet('confirmingPlaceholders', true);

    expect(SmsCampaign::count())->toBe(0);
});

it('asks before it schedules unsupported placeholders', function () {
    smsCreateForm()
        ->set('send_mode', 'schedule')
        ->set('scheduled_at', now()->addDay()->format('Y-m-d\TH:i'))
        ->call('save')
        ->assertSet('confirmingPlaceholders', true);

    expect(SmsCampaign::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('saves a message without unsupported placeholders directly', function () {
    smsCreateForm('Hi {first_name}, your order is on its way.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    expect(SmsCampaign::count())->toBe(1);
});

it('does not remember a confirmation', function () {
    // The confirmed save fails on the name, so nothing is sent.
    $component = smsCreateForm()->set('name', '')
        ->call('sendAnyway')
        ->assertHasErrors('name')
        ->assertSet('confirmingPlaceholders', false);

    $component->set('name', 'Dispatch')
        ->set('body', 'Now {{discount}}% off')
        ->call('save')
        ->assertSet('confirmingPlaceholders', true);

    expect(SmsCampaign::count())->toBe(0);
});

it('refuses to send anyway without the create permission', function () {
    $component = smsCreateForm();

    $this->actingAsUserWithPermissions(['view crm sms-campaigns']);

    $component->call('sendAnyway')->assertForbidden();

    expect(SmsCampaign::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('warns in the campaign and template forms and in the preview', function () {
    $campaign = SmsCampaign::create(['name' => 'Draft', 'body' => SMS_LEGACY_BODY, 'status' => 'draft']);
    $template = SmsTemplate::create(['name' => 'Legacy', 'body' => SMS_LEGACY_BODY]);

    $forms = [
        smsCreateForm(),
        Livewire::test(SmsCampaignEdit::class, ['campaign' => $campaign]),
        Livewire::test(SmsTemplateCreate::class)->set('body', SMS_LEGACY_BODY),
        Livewire::test(SmsTemplateEdit::class, ['template' => $template]),
    ];

    foreach ($forms as $form) {
        $form->assertSee(smsPlaceholderWarning())
            ->assertSee(__('laravel-crm::lang.sms_placeholders_hint'))
            ->assertDontSee(__('laravel-crm::lang.placeholders_hint'));

        $before = substr_count($form->html(), e(smsPlaceholderWarning()));
        $form->call('openPreview');

        expect(substr_count($form->html(), e(smsPlaceholderWarning())))->toBe($before + 1);

        $form->set('body', 'Hi {first_name}')
            ->call('openPreview')
            ->assertDontSee('{{order_id}}');
    }
});

it('warns on the campaign page only while the message can still be stopped', function (string $status, bool $warns) {
    $campaign = SmsCampaign::create(['name' => 'Legacy', 'body' => SMS_LEGACY_BODY, 'status' => $status]);

    $page = Livewire::test(SmsCampaignShow::class, ['campaign' => $campaign])->call('openPreview');

    $warns ? $page->assertSee(smsPlaceholderWarning()) : $page->assertDontSee(smsPlaceholderWarning());
})->with([
    ['draft', true],
    ['scheduled', true],
    ['sent', false],
    ['cancelled', false],
]);

it('says on the template page how to correct it, and leaves the template as it is', function (bool $isSystem, string $fix, string $otherFix) {
    $template = SmsTemplate::create(['name' => 'Legacy', 'body' => SMS_LEGACY_BODY, 'is_system' => $isSystem]);

    Livewire::test(SmsTemplateShow::class, ['template' => $template])
        ->assertSee(smsPlaceholderWarning())
        ->assertSee(__('laravel-crm::lang.'.$fix))
        ->assertDontSee(__('laravel-crm::lang.'.$otherFix));

    expect($template->fresh()->body)->toBe(SMS_LEGACY_BODY);
})->with([
    'custom' => [false, 'sms_unsupported_placeholders_edit', 'sms_unsupported_placeholders_clone'],
    'system' => [true, 'sms_unsupported_placeholders_clone', 'sms_unsupported_placeholders_edit'],
]);

it('has no warning on a template with supported placeholders only', function () {
    $template = SmsTemplate::create(['name' => 'Fine', 'body' => 'Hi {first_name}']);

    Livewire::test(SmsTemplateShow::class, ['template' => $template])
        ->assertDontSee('alert-warning')
        ->assertDontSee(__('laravel-crm::lang.sms_unsupported_placeholders_edit'));
});
