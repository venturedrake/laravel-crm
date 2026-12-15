@extends('laravel-crm::layouts.portal', ['hideNav' => true])

@php
    $signedAction = url()->current().'?signature='.request()->input('signature').'&expires='.request()->input('expires');
    $isAccepted = (bool) $quote->accepted_at;
    $isRejected = (bool) $quote->rejected_at;
    $isOrdered = $quote->hasOrders();
    $isExpired = $quote->isExpired();
    $isPending = ! $isAccepted && ! $isRejected && ! $isOrdered && ! $isExpired;

    if ($isAccepted) {
        $statusLabel = ucfirst(__('laravel-crm::lang.accepted'));
        $statusClass = 'badge-success';
    } elseif ($isRejected) {
        $statusLabel = ucfirst(__('laravel-crm::lang.rejected'));
        $statusClass = 'badge-error';
    } elseif ($isOrdered) {
        $statusLabel = ucfirst(__('laravel-crm::lang.ordered'));
        $statusClass = 'badge-success';
    } elseif ($isExpired) {
        $statusLabel = ucfirst(__('laravel-crm::lang.quote_expired'));
        $statusClass = 'badge-error';
    } elseif ($validUntil = $quote->validUntil()) {
        $statusLabel = ucfirst(__('laravel-crm::lang.expires_in')).' '.$validUntil->longAbsoluteDiffForHumans();
        $statusClass = 'badge-neutral';
    } else {
        $statusLabel = ucfirst(__('laravel-crm::lang.pending'));
        $statusClass = 'badge-neutral';
    }

@endphp

@section('content')

    <x-mary-header
        :title="crm_money($quote->total, $quote->currency).' '.$quote->currency"
        :subtitle="ucfirst(__('laravel-crm::lang.quote')).' · '.$quote->quote_id"
    >
        <x-slot:actions>
            <x-mary-badge :value="$statusLabel" class="{{ $statusClass }}" />

            @if($isPending)
                <form action="{{ $signedAction }}" method="POST" class="inline">
                    @csrf
                    <input type="hidden" name="action" value="accept" />
                    <x-mary-button type="submit" class="btn-success btn-sm" :label="ucfirst(__('laravel-crm::lang.accept'))" />
                </form>

                <form action="{{ $signedAction }}" method="POST" class="inline">
                    @csrf
                    <input type="hidden" name="action" value="reject" />
                    <x-mary-button type="submit" class="btn-error btn-sm" :label="ucfirst(__('laravel-crm::lang.reject'))" />
                </form>
            @endif

            <form action="{{ $signedAction }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="action" value="download" />
                <x-mary-button type="submit" icon="o-arrow-down-tray" class="btn-neutral btn-sm" :label="ucfirst(__('laravel-crm::lang.download'))" />
            </form>
        </x-slot:actions>
    </x-mary-header>

    <div class="bg-white rounded-box shadow overflow-hidden p-6 md:p-10">
        @include('laravel-crm::portal.partials.document-frame')
    </div>

@endsection
