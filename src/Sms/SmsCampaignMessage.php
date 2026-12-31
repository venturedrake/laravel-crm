<?php

namespace VentureDrake\LaravelCrm\Sms;

use VentureDrake\LaravelCrm\Models\SmsCampaignRecipient;
use VentureDrake\LaravelCrm\Support\CampaignClickLink;

class SmsCampaignMessage
{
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
     * and an unsubscribe URL appended.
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

        $body = self::substitute($campaign->body ?? '', $data);
        $body = self::rewriteLinks($body, $recipient->tracking_token);

        $unsubscribeUrl = route('laravel-crm.sms-tracking.unsubscribe', ['token' => $recipient->tracking_token]);

        return self::appendOptOut($body, $unsubscribeUrl);
    }

    /**
     * Render a sample body for the preview drawer using placeholder sample data.
     */
    public static function renderPreview(string $body): string
    {
        $sample = [
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'full_name' => 'Jane Smith',
            'company_name' => config('app.name'),
        ];

        return self::appendOptOut(self::substitute($body, $sample), 'https://example.com/unsubscribe');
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
     * with links rewritten through a stub tracking URL and the unsubscribe
     * footer appended — so segment counting matches what is actually sent.
     */
    private static function estimateRenderedBody(string $body): string
    {
        $stubToken = str_repeat('x', 40);

        $rewritten = self::rewriteLinks($body, $stubToken);

        $unsubscribeUrl = route('laravel-crm.sms-tracking.unsubscribe', ['token' => $stubToken]);

        return self::appendOptOut($rewritten, $unsubscribeUrl);
    }

    /**
     * Append the unsubscribe link. The STOP instruction is left out when the
     * body already has one, so the recipient doesn't read it twice.
     */
    private static function appendOptOut(string $body, string $unsubscribeUrl): string
    {
        $hasStopInstruction = preg_match('/\b(?:reply|text|send)\s+["\']?STOP\b/i', $body) === 1;

        return rtrim($body)."\n".($hasStopInstruction ? 'Unsubscribe: ' : 'Reply STOP to opt out or visit ').$unsubscribeUrl;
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
