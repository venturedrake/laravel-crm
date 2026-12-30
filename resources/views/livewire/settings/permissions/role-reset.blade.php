<dialog id="modalResetRole{{ $role->id }}" class="modal">
    <div class="modal-box text-left whitespace-normal">
        <h3 class="text-lg font-bold">{{ ucfirst(__('laravel-crm::lang.reset_role')) }}: {{ $role->name }}</h3>
        <p class="py-4">{{ ucfirst(__('laravel-crm::lang.reset_role_warning')) }}</p>
        <div class="modal-action">
            <form method="dialog">
                <button class="btn">{{ ucfirst(__('laravel-crm::lang.cancel')) }}</button>
                <button wire:click="delete({{ $role->id }})" class="btn btn-error text-white">{{ ucfirst(__('laravel-crm::lang.reset_role')) }}</button>
            </form>
        </div>
    </div>
</dialog>
