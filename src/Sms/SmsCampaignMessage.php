<?php

namespace VentureDrake\LaravelCrm\Sms;

use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Support\CampaignClickLink;

class SmsCampaignMessage
{
    /**
     * An opt-out sentence that an author may have typed, such as "Reply STOP to
     * unsubscribe from these messages". The footer replaces it. A wording that is
     * not listed here is kept, because STOP may mean something else in it:
     * "Reply STOP to cancel your appointment". A line break ends the sentence,
     * unless the next line goes on in lower case.
     */
    private const OPT_OUT_SENTENCE = '(?:reply|text|send)\h+["\'“”‘’(\[]?stop["\'“”‘’)\]]?'
        .'(?:\h+to\h+(?:unsubscribe|opt[\h-]?out|stop)'
        .'(?:\h+(?:(?:from|of|receiving|getting)\h+)*(?:(?:all|any|our|these|this|further|future|more|marketing|promotional|sms|text)\h+)*(?:messages?|msgs?|texts?|sms|alerts?|updates?|list))?'
        .'(?:\h+(?:at\h+)?any\h?time)?)?'
        .'\h*(?:[.!]+(?=\s|\z)|(?=\R(?!\h*(?-i:\p{Ll}))|\z))';

    public static function availablePlaceholders(): array
    {
        return [
            'first_name' => 'Recipient first name',
            'last_name' => 'Recipient last name',
            'full_name' => 'Recipient full name',
            'company_name' => 'Your company name',
        ];
    }

    /**
     * Build the final SMS body that will be sent to the recipient — with
     * placeholders substituted, links rewritten through the click-tracker,
     * and the opt-out instruction with an unsubscribe URL appended.
     */
    public static function renderBody(SmsCampaignRecipient $recipient): string
    {
        $campaign = $recipient->campaign;
        $person = $recipient->person;

        $data = [
            'first_name' => $person?->first_name ?? '',
            'last_name' => $person?->last_name ?? '',
            'full_name' => trim(($person?->first_name ?? '').' '.($person?->last_name ?? '')),
            'company_name' => config('app.name'),
        ];

        return self::compose(
            $campaign->body ?? '',
            $data,
            route('laravel-crm.sms-tracking.unsubscribe', ['token' => $recipient->tracking_token]),
            $recipient->tracking_token,
        );
    }

    /**
     * Render a sample body for the preview drawer using placeholder sample data.
     */
    public static function renderPreview(string $body): string
    {
        return self::compose($body, self::sampleData(), 'https://example.com/unsubscribe');
    }

    /**
     * Placeholders in the body, as written, that will not be replaced and so
     * reach the recipient literally. Includes near misses such as
     * `{{ order.id }}` and `{First_Name}`.
     *
     * @return list<string>
     */
    public static function unsupportedPlaceholders(string $body): array
    {
        // A line break cannot be part of a placeholder, so what surrounds a
        // supported one never joins up into a token the author did not write.
        $remaining = self::substitute($body, array_fill_keys(array_keys(self::availablePlaceholders()), "\n"));

        preg_match_all('/\{\{[^{}\r\n]*\w[^{}\r\n]*\}\}|\{[^{}\r\n]*\w[^{}\r\n]*\}/u', $remaining, $matches);

        return array_values(array_unique($matches[0] ?? []));
    }

    /**
     * Estimate how many GSM-7 segments the message takes. SMS over 160 chars
     * is split into multi-part segments of 153 chars each.
     *
     * Important: every link in the body is rewritten to a tracking URL on send,
     * and an unsubscribe URL is appended. To give the user an accurate count
     * (and avoid surprise ClickSend charges), measure the body the recipient
     * will actually receive — not the source body.
     */
    public static function segmentCount(string $body): int
    {
        $estimated = self::estimateRenderedBody($body);

        $length = mb_strlen($estimated);

        if ($length === 0) {
            return 0;
        }

        if ($length <= 160) {
            return 1;
        }

        return (int) ceil($length / 153);
    }

    /**
     * Build a representative version of the SMS body the recipient will see —
     * with sample recipient data, links rewritten through a stub tracking URL and
     * the unsubscribe footer appended — so segment counting matches what is sent.
     */
    private static function estimateRenderedBody(string $body): string
    {
        $stubToken = str_repeat('x', 40);

        return self::compose(
            $body,
            self::sampleData(),
            route('laravel-crm.sms-tracking.unsubscribe', ['token' => $stubToken]),
            $stubToken,
        );
    }

    /** Stand-in recipient for the preview and the segment estimate. */
    private static function sampleData(): array
    {
        return [
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'full_name' => 'Jane Smith',
            'company_name' => config('app.name'),
        ];
    }

    /**
     * The one place a message is put together, so that the preview, the segment
     * count and the sent text cannot differ. Links are only rewritten when there
     * is a token to track them with.
     */
    private static function compose(string $body, array $data, string $unsubscribeUrl, ?string $token = null): string
    {
        // Before substitution, so that a contact's name is never taken for an
        // opt-out sentence.
        $body = self::substitute(self::withoutOptOut($body), $data);

        if ($token !== null) {
            $body = self::rewriteLinks($body, $token);
        }

        $body = rtrim($body);

        return ($body === '' ? '' : $body."\n").'Reply STOP to opt out or visit '.$unsubscribeUrl;
    }

    /**
     * Remove the author's own opt-out sentence, because the footer has one.
     */
    private static function withoutOptOut(string $body): string
    {
        $sentence = self::OPT_OUT_SENTENCE;

        // At the start of the body or after a finished sentence, a bare "Reply
        // STOP." is an opt-out too. After a question, an emoji or a line without
        // a full stop it may answer what comes before it ("To cancel your
        // booking:"), so there the sentence has to say what it is for. The first
        // alternative skips a list number, "2. Reply STOP to opt out", because
        // its full stop ends no sentence and the number would be left behind.
        $stripped = preg_replace_callback(
            '/(?:(?m:^)\h*|(?<=[.!?…]\h))\d{1,2}\.\h+(*SKIP)(*FAIL)'
            .'|(?<lead>\A\s*|(?<=[.!…]|[.!…][)"\'”’])\s+|(?:\h*\R\s*|(?<=[?]|\p{So}|\x{FE0F})\s+)(?=\w+\h+\S+\h+to\h))'
            .'(?:'.$sentence.'(?<trail>\s*))+/iu',
            // Keep the wider of the gaps on either side, so paragraphs stay apart.
            fn ($m) => substr_count($m['lead'], "\n") >= substr_count($m['trail'], "\n") ? $m['lead'] : $m['trail'],
            $body
        );

        // Null when the body is not valid UTF-8.
        return $stripped === null || $stripped === $body ? $body : trim($stripped);
    }

    private static function substitute(string $text, array $data): string
    {
        // `{{key}}` is accepted as well as `{key}`, and replaced whole.
        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}|\{(\w+)\}/', function ($m) use ($data) {
            $key = ($m[1] ?? '') !== '' ? $m[1] : $m[2];

            return array_key_exists($key, $data) ? (string) $data[$key] : $m[0];
        }, $text);
    }

    private static function rewriteLinks(string $body, string $token): string
    {
        return preg_replace_callback('#https?://\S+#i', function ($matches) use ($token) {
            $url = rtrim($matches[0], ".,;:!?\"')]");
            $trailing = substr($matches[0], strlen($url));

            $tracking = CampaignClickLink::signedUrl('laravel-crm.sms-tracking.click', $token, $url);

            return $tracking.$trailing;
        }, $body);
    }
}
