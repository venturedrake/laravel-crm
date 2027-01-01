<?php

/*
 * Creating an order from a quote prefills the custom fields the two share
 * (#183). Shared means one field attached to both quotes and orders: fields
 * are never matched on their label. Only the form is filled, so the quote is
 * never changed and what the user saves on the order wins.
 */

use Illuminate\Support\Str;
use Livewire\Livewire;
use VentureDrake\LaravelCrm\Livewire\Orders\OrderCreate;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Field;
use VentureDrake\LaravelCrm\Models\FieldGroup;
use VentureDrake\LaravelCrm\Models\FieldModel;
use VentureDrake\LaravelCrm\Models\FieldOption;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;

beforeEach(function () {
    $this->user = $this->actingAsUserWithPermissions([
        'view crm orders', 'create crm orders', 'edit crm orders',
    ]);

    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);
    Setting::updateOrCreate(['name' => 'team'], ['value' => 'related']);

    $pipeline = Pipeline::create([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Order Pipeline',
        'model' => Order::class,
    ]);
    $pipeline->pipelineStages()->create([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Draft',
        'order' => 0,
    ]);

    AddressType::firstOrCreate(['name' => 'Billing']);
    AddressType::firstOrCreate(['name' => 'Shipping']);
});

/**
 * A custom field attached to each of the given models.
 */
function carriedField(array $models, array $attributes = []): Field
{
    $field = Field::create(array_merge([
        'external_id' => Str::uuid()->toString(),
        'name' => 'Project Code',
        'key' => 'project_code_'.Str::random(6),
        'type' => 'text',
    ], $attributes));

    foreach ($models as $model) {
        FieldModel::create([
            'external_id' => Str::uuid()->toString(),
            'field_id' => $field->id,
            'model' => $model,
        ]);
    }

    return $field;
}

function carriedOption(Field $field, string $value): FieldOption
{
    return $field->fieldOptions()->create([
        'external_id' => Str::uuid()->toString(),
        'value' => $value,
        'label' => ucfirst($value),
        'order' => $field->fieldOptions()->count() + 1,
    ]);
}

/**
 * A quote with the given stored values, keyed by field id.
 */
function quoteWithFieldValues(array $values): Quote
{
    $quote = Quote::create([
        'organization_id' => Organization::create(['name' => 'Urban Nurseries'])->id,
        'title' => 'Spring planting',
        'currency' => 'USD',
    ]);

    foreach ($values as $fieldId => $value) {
        $quote->fields()->updateOrCreate(['field_id' => $fieldId], ['value' => $value]);
    }

    return $quote;
}

function newOrderFromQuote(Quote $quote)
{
    return Livewire::test(OrderCreate::class, ['fromModelType' => 'quote', 'fromModelId' => $quote->id]);
}

/**
 * The value stored for a field, failing if there is not exactly one row.
 */
function carriedValue(Quote|Order $model, Field $field): ?string
{
    return $model->fields()->where('field_id', $field->id)->sole()->value;
}

test('a shared field is prefilled from the quote and saved without being touched', function () {
    $group = FieldGroup::create(['external_id' => Str::uuid()->toString(), 'name' => 'Project']);
    $field = carriedField([Quote::class, Order::class], ['field_group_id' => $group->id]);
    $quote = quoteWithFieldValues([$field->id => 'DEC31']);

    newOrderFromQuote($quote)
        ->assertSeeHtml('fields.'.$field->id)
        ->assertSet('fields', [$field->id => 'DEC31'])
        ->call('save')
        ->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe('DEC31')
        ->and(carriedValue($quote, $field))->toBe('DEC31');
});

test('what the user enters on the order wins and the quote keeps its value', function (string $entered) {
    $field = carriedField([Quote::class, Order::class], ['default' => 'NONE']);
    $quote = quoteWithFieldValues([$field->id => 'DEC31']);

    newOrderFromQuote($quote)
        ->assertSet('fields.'.$field->id, 'DEC31')
        ->set('fields.'.$field->id, $entered)
        ->call('save')
        ->assertHasNoErrors();

    expect((string) carriedValue(Order::latest('id')->first(), $field))->toBe($entered)
        ->and(carriedValue($quote, $field))->toBe('DEC31');
})->with(['edited' => 'JAN15', 'cleared' => '']);

test('separate fields with the same label are not matched', function () {
    $quoteField = carriedField([Quote::class]);
    $orderField = carriedField([Order::class], ['default' => 'NONE']);
    $quote = quoteWithFieldValues([$quoteField->id => 'DEC31']);

    newOrderFromQuote($quote)
        ->assertSet('fields', [$orderField->id => 'NONE'])
        ->call('save')
        ->assertHasNoErrors();

    $order = Order::latest('id')->first();

    expect($order->fields()->count())->toBe(1)
        ->and(carriedValue($order, $orderField))->toBe('NONE');
});

test('a shared field the quote has no value for keeps the default', function () {
    $field = carriedField([Quote::class, Order::class], ['default' => 'NONE']);
    $quote = quoteWithFieldValues([]);
    $quote->fields()->where('field_id', $field->id)->forceDelete();

    newOrderFromQuote($quote)->assertSet('fields', [$field->id => 'NONE']);
});

test('every field type carries over', function (string $type) {
    $field = carriedField([Quote::class, Order::class], ['type' => $type]);
    $ids = [];

    if (in_array($type, ['select', 'radio', 'checkbox_multiple'], true)) {
        foreach (['low', 'medium', 'high'] as $value) {
            $ids[] = (string) carriedOption($field, $value)->id;
        }
    }

    [$stored, $form] = match ($type) {
        'date' => ['2026-12-31', '2026-12-31'],
        'checkbox' => ['1', true],
        'select', 'radio' => [$ids[1], $ids[1]],
        'checkbox_multiple' => [json_encode([$ids[0], $ids[2]]), [$ids[0], $ids[2]]],
        default => ['DEC31', 'DEC31'],
    };

    newOrderFromQuote(quoteWithFieldValues([$field->id => $stored]))
        ->assertSet('fields', [$field->id => $form])
        ->call('save')
        ->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe($stored);
})->with(['text', 'textarea', 'date', 'checkbox', 'select', 'radio', 'checkbox_multiple']);

test('an option stored by its value, as older rows are, is carried over as its id', function () {
    $field = carriedField([Quote::class, Order::class], ['type' => 'select']);
    $high = carriedOption($field, 'high');

    newOrderFromQuote(quoteWithFieldValues([$field->id => 'high']))
        ->assertSet('fields', [$field->id => (string) $high->id])
        ->call('save')
        ->assertHasNoErrors();
});

test('a blank on the quote is not replaced by the default', function (string $type, ?string $stored, mixed $form) {
    $field = carriedField([Quote::class, Order::class], ['type' => $type]);
    $default = match ($type) {
        'checkbox' => '1',
        'select' => (string) carriedOption($field, 'low')->id,
        'checkbox_multiple' => json_encode([(string) carriedOption($field, 'low')->id]),
        default => 'NONE',
    };
    $field->update(['default' => $default]);

    newOrderFromQuote(quoteWithFieldValues([$field->id => $stored]))
        ->assertSet('fields', [$field->id => $form], true)
        ->call('save')
        ->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe($stored);
})->with([
    'text' => ['text', null, null],
    'checkbox' => ['checkbox', '0', false],
    'select' => ['select', null, null],
    'checkbox_multiple' => ['checkbox_multiple', '[]', []],
]);

test('a deleted option is dropped and the order still saves', function (string $type) {
    $field = carriedField([Quote::class, Order::class], ['type' => $type]);
    $low = (string) carriedOption($field, 'low')->id;
    $high = (string) carriedOption($field, 'high')->id;
    $gone = carriedOption($field, 'gone');
    $multiple = $type === 'checkbox_multiple';

    $field->update(['default' => $multiple ? json_encode([$low]) : $low]);
    $quote = quoteWithFieldValues([
        $field->id => $multiple ? json_encode([(string) $gone->id, $high]) : (string) $gone->id,
    ]);
    $gone->delete();

    // A single choice has nothing left, so it falls back to the default.
    newOrderFromQuote($quote)
        ->assertSet('fields', [$field->id => $multiple ? [$high] : $low])
        ->call('save')
        ->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe($multiple ? json_encode([$high]) : $low);
})->with(['select', 'radio', 'checkbox_multiple']);

test('a value that does not fit the type the field was changed to is dropped', function (string $from, string $to, string $stored, ?string $default) {
    $field = carriedField([Quote::class, Order::class], ['type' => $from]);
    $quote = quoteWithFieldValues([$field->id => $stored]);
    $field->update(['type' => $to, 'default' => $default]);

    newOrderFromQuote($quote)
        ->assertSet('fields', [$field->id => $default], true)
        ->call('save')
        ->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe($default)
        ->and(carriedValue($quote, $field))->toBe($stored);
})->with([
    'text to date' => ['text', 'date', 'DEC31', null],
    'text to date with a default' => ['text', 'date', 'PROJ-1234', '2026-12-31'],
    'checkbox to date' => ['checkbox', 'date', '1', null],
    'long textarea to text' => ['textarea', 'text', str_repeat('a', 256), 'NONE'],
]);

test('a value from another type does not tick a single checkbox', function (string $from, string $stored, ?string $default, bool $required) {
    $field = carriedField([Quote::class, Order::class], ['type' => $from]);
    $quote = quoteWithFieldValues([$field->id => $stored]);
    $field->update(['type' => 'checkbox', 'default' => $default, 'required' => $required]);

    $form = newOrderFromQuote($quote)
        ->assertSet('fields', [$field->id => (bool) $default], true)
        ->call('save');

    if ($required) {
        $form->assertHasErrors('fields.'.$field->id);

        return;
    }

    $form->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe($default ? '1' : '0');
})->with([
    'text' => ['text', 'No', null, false],
    'text, ticked by default' => ['text', 'No', '1', false],
    'text, required' => ['text', 'No', null, true],
    'date' => ['date', '2026-12-31', null, false],
    'multiple checkbox with nothing ticked' => ['checkbox_multiple', '[]', null, false],
]);

test('a value from another type does not clear the default of a multiple checkbox', function (string $from, ?string $stored) {
    $field = carriedField([Quote::class, Order::class], ['type' => $from]);
    $low = (string) carriedOption($field, 'low')->id;
    $high = (string) carriedOption($field, 'high')->id;
    $quote = quoteWithFieldValues([$field->id => $stored ?? $high]);
    $field->update(['type' => 'checkbox_multiple', 'default' => json_encode([$low]), 'required' => true]);

    newOrderFromQuote($quote)
        ->assertSet('fields', [$field->id => [$low]], true)
        ->call('save')
        ->assertHasNoErrors();
})->with([
    'text' => ['text', 'DEC31'],
    'checkbox' => ['checkbox', '1'],
    'select' => ['select', null],
]);

test('a value that still fits the type the field was changed to is kept', function () {
    $field = carriedField([Quote::class, Order::class]);
    $quote = quoteWithFieldValues([$field->id => '2026-12-31']);
    $field->update(['type' => 'date']);

    newOrderFromQuote($quote)->assertSet('fields', [$field->id => '2026-12-31']);
});

test('a blank on a required field is not replaced by the default', function (string $type, ?string $stored, mixed $form, string $default) {
    $field = carriedField([Quote::class, Order::class], ['type' => $type, 'required' => true, 'default' => $default]);

    newOrderFromQuote(quoteWithFieldValues([$field->id => $stored]))
        ->assertSet('fields', [$field->id => $form], true)
        ->call('save')
        ->assertHasErrors('fields.'.$field->id);
})->with([
    'text' => ['text', null, null, 'NONE'],
    'checkbox' => ['checkbox', '0', false, '1'],
]);

test('nothing is carried over when the order form hides custom fields', function () {
    config(['laravel-crm.orders.form.custom_fields' => false]);

    $field = carriedField([Quote::class, Order::class], ['default' => 'NONE']);
    $quote = quoteWithFieldValues([$field->id => 'DEC31']);

    newOrderFromQuote($quote)
        ->assertSet('fields', [$field->id => 'NONE'])
        ->call('save')
        ->assertHasNoErrors();

    expect(carriedValue(Order::latest('id')->first(), $field))->toBe('NONE');
});
