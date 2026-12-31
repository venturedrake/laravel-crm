<?php

use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\SmsCampaign;
use VentureDrake\LaravelCrm\Sms\SmsCampaignMessage;

/*
 * Issue #182. The footer always has the opt-out instruction, so a "Reply STOP"
 * sentence typed by the author is left out of the message. The preview, the sent
 * text and the segment count all have to agree on that.
 */

function smsSentBody(string $body, array $person = ['first_name' => 'Jane', 'last_name' => 'Smith']): string
{
    $campaign = SmsCampaign::create(['name' => 'Test', 'body' => $body, 'status' => 'draft']);

    return SmsCampaignMessage::renderBody(
        $campaign->recipients()->create(['person_id' => Person::create($person)->id])
    );
}

/** The preview without its footer. */
function smsPreviewWithoutFooter(string $body): string
{
    $preview = SmsCampaignMessage::renderPreview($body);
    $footer = 'Reply STOP to opt out or visit https://example.com/unsubscribe';

    expect($preview)->toEndWith($footer);

    return rtrim(substr($preview, 0, -strlen($footer)), "\n");
}

dataset('templates with an opt-out sentence', [
    'appointment' => ['Hi {{first_name}}, this is a reminder about your appointment tomorrow. Reply STOP to unsubscribe.'],
    'flash sale' => ['🔥 Flash Sale! {{discount}}% off today only. Visit our site now. Reply STOP to unsubscribe.'],
    'delivery' => ['Hi {{first_name}}, your order #{{order_id}} has been dispatched and is on its way. Reply STOP to unsubscribe.'],
    're-engagement' => ['Hi {{first_name}}, we haven\'t heard from you in a while. Come back and see what\'s new! Reply STOP to opt out.'],
    'welcome' => ['Welcome to {company_name}, {first_name}! Thanks for joining us. Reply STOP to opt out.'],
]);

it('has one opt-out instruction and one unsubscribe link', function (string $body) {
    $preview = SmsCampaignMessage::renderPreview($body);
    $sent = smsSentBody($body);

    foreach ([$preview, $sent] as $message) {
        expect(substr_count($message, 'STOP'))->toBe(1)
            ->and(preg_match_all('#https?://\S+#', $message))->toBe(1);
    }

    $withoutUrl = fn (string $message) => preg_replace('#https?://\S+#', 'URL', $message);

    expect($withoutUrl($sent))->toBe($withoutUrl($preview));
})->with('templates with an opt-out sentence');

it('leaves out an opt-out sentence', function (string $sentence) {
    expect(smsPreviewWithoutFooter("Sale today. {$sentence}"))->toBe('Sale today.');
})->with([
    'Reply STOP to unsubscribe.',
    'Reply STOP to unsubscribe',
    'reply stop to opt out',
    'Reply STOP to opt-out!',
    'Text STOP to stop.',
    'Send STOP to opt out.',
    'Reply STOP.',
    'Reply STOP',
    'Reply "STOP" to unsubscribe.',
    'Reply “STOP” to unsubscribe.',
    "Reply 'STOP' to unsubscribe.",
    'Reply [STOP] to unsubscribe.',
    'Reply STOP to unsubscribe from these messages.',
    'Reply STOP to stop receiving our marketing messages.',
    'Reply STOP to opt out of all future texts.',
    'Reply STOP to opt out at any time.',
    'Reply STOP to opt out. Text STOP to unsubscribe.',
]);

it('keeps the text around the sentence', function (string $body, string $expected) {
    expect(smsPreviewWithoutFooter($body))->toBe($expected);
})->with([
    'mid-body' => ['Sale today. Reply STOP to opt out. See you soon.', 'Sale today. See you soon.'],
    'first' => ['Reply STOP to opt out. Sale today.', 'Sale today.'],
    'own line' => ["Sale today\nReply STOP to opt out\nSee you soon", "Sale today\nSee you soon"],
    'paragraph' => ["Sale today.\n\nReply STOP to opt out.\n\nSee you.", "Sale today.\n\nSee you."],
    'line start' => ["Sale today\nReply STOP to opt out. See you.", "Sale today\nSee you."],
    'windows line ends' => ["Sale today\r\nReply STOP to opt out.\r\nSee you.", "Sale today\r\nSee you."],
    'after an emoji' => ['Sale today 🔥 Reply STOP to opt out', 'Sale today 🔥'],
    'after a question' => ['Had enough? Reply STOP to opt out.', 'Had enough?'],
    'bare, on its own line after a sentence' => ["Sale today.\nReply STOP\nSee you.", "Sale today.\nSee you."],
    'question on the line before' => ["Had enough?\nReply STOP to opt out.", 'Had enough?'],
    'after a number that ends a sentence' => ['See you at 9. Reply STOP to opt out.', 'See you at 9.'],
    'later in a list item' => ["1. Sale today. Reply STOP to opt out.\n2. See you.", "1. Sale today.\n2. See you."],
    'after a link' => ['Shop: https://example.com. Reply STOP to opt out.', 'Shop: https://example.com.'],
]);

it('keeps wording that is not a plain opt-out sentence', function (string $body) {
    expect(smsPreviewWithoutFooter($body))->toBe($body);
})->with([
    'Reply STOP to cancel your appointment.',
    'Reply STOP to stop your subscription.',
    'Reply STOP to opt out, HELP for help.',
    'Cancel your appointment? Reply STOP.',
    "Need to cancel your appointment?\nReply STOP.",
    "Need to cancel your appointment?\r\n\r\nReply STOP.",
    "To cancel your booking:\nReply STOP\nTo confirm:\nReply YES",
    'Cancel your appointment? 👉 Reply STOP.',
    "Reply STOP\nto cancel your appointment.",
    "1. Reply YES to confirm\n2. Reply STOP to opt out\n3. Reply HELP for help",
    "Options:\r\n 1. Reply YES to confirm.\r\n 2. Reply STOP to opt out.",
    '1. Reply STOP to opt out.',
    '1. Reply YES to confirm. 2. Reply STOP to opt out.',
    "See you at 9.\nReply STOP to unsubscribe\nor call 1300 000 000.",
    'You can also reply STOP to opt out.',
    'Do not reply STOP to unsubscribe.',
    'Reply STOPPED to opt out.',
    'Reply STOP to opt out or visit our site.',
    'We never stop. Text us.',
]);

it('sends only the footer when the body is only the sentence', function () {
    expect(SmsCampaignMessage::renderPreview('Reply STOP to unsubscribe.'))
        ->toBe('Reply STOP to opt out or visit https://example.com/unsubscribe');
});

it('does not take recipient data for an opt-out sentence', function () {
    expect(smsSentBody('{first_name}', ['first_name' => 'Reply STOP']))->toStartWith("Reply STOP\nReply STOP to opt out");
});

it('leaves a body that is not valid utf-8 alone', function () {
    expect(SmsCampaignMessage::renderPreview("Caf\xE9. Reply STOP."))->toStartWith("Caf\xE9. Reply STOP.\n");
});

it('counts the segments of the message that is sent', function (int $padding) {
    $body = 'Hi {first_name}, '.str_repeat('a', $padding).'. See https://example.com/offer. Reply STOP to unsubscribe from these messages.';
    $length = mb_strlen(smsSentBody($body));

    expect(SmsCampaignMessage::segmentCount($body))->toBe($length <= 160 ? 1 : (int) ceil($length / 153));
})->with(fn () => range(1, 153, 4));

it('lists the placeholders that will not be replaced', function (string $body, array $expected) {
    expect(SmsCampaignMessage::unsupportedPlaceholders($body))->toBe($expected);
})->with([
    'legacy order' => ['Hi {{first_name}}, your order #{{order_id}} is on its way.', ['{{order_id}}']],
    'legacy discount' => ['Flash Sale! {{discount}}% off', ['{{discount}}']],
    'single brace' => ['Order {order_id}', ['{order_id}']],
    'supported' => ['{first_name} {last_name} {{full_name}} {{ company_name }}', []],
    'near misses' => ['{{ order.id }} {First_Name} { first_name } {first name}', ['{{ order.id }}', '{First_Name}', '{ first_name }', '{first name}']],
    'duplicates' => ['{{order_id}} {{order_id}} {order_id}', ['{{order_id}}', '{order_id}']],
    'non-latin' => ['{prénom}', ['{prénom}']],
    'not placeholders' => ['Smile {} {{ }} :-} {', []],
    'empty' => ['', []],
]);
