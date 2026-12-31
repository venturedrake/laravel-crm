{{-- Warns about placeholders in $body that are not replaced. $fix: optional extra line that says how to correct them. --}}
@php($unsupportedPlaceholders = \VentureDrake\LaravelCrm\Sms\SmsCampaignMessage::unsupportedPlaceholders($body ?? ''))
@if($unsupportedPlaceholders !== [])
    <x-mary-alert icon="o-exclamation-triangle" class="alert-warning {{ $class ?? '' }}">
        <div class="wrap-anywhere">{{ __('laravel-crm::lang.sms_unsupported_placeholders', ['placeholders' => implode(', ', $unsupportedPlaceholders)]) }}</div>
        @isset($fix)
            <div class="mt-2">{{ $fix }}</div>
        @endisset
    </x-mary-alert>
@endif
