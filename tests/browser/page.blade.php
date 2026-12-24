<!DOCTYPE html>
<html><head><meta name="csrf-token" content="{{ csrf_token() }}">
@livewireStyles
{{ \Illuminate\Support\Facades\Vite::useBuildDirectory('vendor/laravel-crm')->withEntryPoints(['resources/css/app.css', 'resources/js/app.js']) }}
</head><body>
{{-- Issue #162: a wire:navigate link outside the Livewire root, so a spec
     can leave the page the way the CRM's Mary links do. --}}
@isset($away)<a id="nav-away" href="{{ $away }}" wire:navigate>Away</a>@endisset
@livewire($component, $parameters)
{{-- As in layouts/app.blade.php, so a toast() effect has its handler. --}}
<x-mary-toast />
@livewireScripts
</body></html>
