{{-- For the Send drawers: fills To in the browser, so picking an address sends no request. --}}
@if($this->recipientSuggestions)
    <div class="text-sm">
        <p>{{ ucfirst(__('laravel-crm::lang.no_primary_email_choose')) }}</p>
        <div class="flex flex-wrap gap-2 mt-2">
            @foreach($this->recipientSuggestions as $address)
                <button type="button" class="btn btn-xs btn-outline max-w-full h-auto break-all" x-on:click="$wire.to = {{ \Illuminate\Support\Js::from($address) }}">{{ $address }}</button>
            @endforeach
        </div>
    </div>
@endif
