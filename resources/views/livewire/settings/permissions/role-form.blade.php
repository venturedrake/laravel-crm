<div>
    <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.details')) }}" separator>
        <div wire:key="details" class="space-y-3">
            @if(isset($role) && $role->isShared())
                <x-mary-alert title="{{ ucfirst(__('laravel-crm::lang.default_role_hint')) }}" icon="o-information-circle" />
            @endif
            <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.name')) }}" required />
            <x-mary-textarea wire:model="description" label="{{ ucfirst(__('laravel-crm::lang.description')) }}" />
        </div>
    </x-mary-card>
</div>
<div>
    <x-mary-card title="{{ ucfirst(__('laravel-crm::lang.permissions')) }}" separator>
        <div wire:key="permissions" class="space-y-3">
            @error('permissions')
                <div class="text-error">{{ $message }}</div>
            @enderror
            @foreach($permissionOptions as $permission)
                <x-mary-checkbox wire:key="permission-{{ $permission['id'] }}" label="{{ $permission['name'] }}" wire:model="permissions" value="{{ $permission['id'] }}" :disabled="$permission['locked']" omit-error right />
                <hr />
            @endforeach
        </div>
    </x-mary-card>
</div>

