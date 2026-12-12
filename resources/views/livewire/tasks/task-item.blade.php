<x-mary-card class="border border-base-300 mt-2">
    <div class="grid gap-3">
        <div class="flex justify-between items-start gap-2">
            <div class="font-bold text-lg min-w-0 flex-1 wrap-anywhere">
                {{ $task->name }}
                <div class="flex flex-row flex-wrap gap-1 mt-1">
                    @if($task->completed_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.complete')) }}" class="badge-sm badge-success h-auto min-h-(--size) py-px leading-tight" />
                    @else
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.pending')) }}" class="badge-sm badge-primary h-auto min-h-(--size) py-px leading-tight" />
                    @endif
                    @if($task->start_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.start_at')) }} {{ $task->start_at->format('h:i A') }} {{ __('laravel-crm::lang.on') }} {{ $task->start_at->toFormattedDateString() }}" class="badge-soft badge-sm h-auto min-h-(--size) py-px leading-tight" />
                    @endif
                    @if($task->due_at)
                        <x-mary-badge value="{{ ucfirst(__('laravel-crm::lang.due')) }} {{ $task->due_at->format('h:i A') }} {{ __('laravel-crm::lang.on') }} {{ $task->due_at->toFormattedDateString() }}" class="badge-soft badge-sm h-auto min-h-(--size) py-px leading-tight" />
                    @endif
                </div>
                @if($related)
                    <div class="flex flex-row flex-wrap items-center gap-2 mt-1 min-w-0">
                        @if(class_basename($task->taskable->getMorphClass()) == 'Person')
                            <x-mary-icon name="fas.user-circle" class="text-sm" />
                            <span class="text-sm min-w-0 wrap-anywhere">
                                <a href="{{ route('laravel-crm.people.show', $task->taskable) }}" class="link link-hover link-primary">{{ $task->taskable->name }}</a>
                            </span>
                        @elseif(class_basename($task->taskable->getMorphClass()) == 'Organization')
                            <x-mary-icon name="fas.building" class="text-sm" />
                            <span class="text-sm min-w-0 wrap-anywhere">
                                <a href="{{ route('laravel-crm.organizations.show', $task->taskable) }}" class="link link-hover link-primary">{{ $task->taskable->name }}</a>
                            </span>
                        @endif
                    </div>
                @endif
            </div>
            <div class="flex items-center gap-2 shrink-0">
                @canany(['edit crm tasks', 'delete crm tasks'])
                    <x-mary-dropdown right>
                        <x-slot:trigger>
                            <x-mary-icon name="o-ellipsis-horizontal" />
                        </x-slot:trigger>
                        @can('edit crm tasks')
                            <x-mary-menu-item wire:click="edit" title="{{ ucfirst(__('laravel-crm::lang.edit')) }}" />
                            @if(! $completed_at)
                                <x-mary-menu-item wire:click="complete" title="{{ ucfirst(__('laravel-crm::lang.complete')) }}" />
                            @endif
                        @endcan
                        @can('delete crm tasks')
                            <x-mary-menu-item onclick="document.getElementById('modalDeleteTaskItem{{ $task->id }}-{{ $this->getId() }}').showModal()" title="{{ ucfirst(__('laravel-crm::lang.delete')) }}" />
                        @endcan
                    </x-mary-dropdown>
                @endcanany
            </div>
        </div>

        @if($editing)
            <x-mary-form wire:submit="update">
                <div class="grid gap-3">
                    <x-mary-input wire:model="name" label="{{ ucfirst(__('laravel-crm::lang.task')) }}" />
                    @include('laravel-crm::livewire.tasks.partials.schedule-fields')
                    <x-mary-textarea wire:model="description" label="{{ ucfirst(__('laravel-crm::lang.further_details')) }}" rows="5" />
                    <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.who_requested_the_task')) }}" wire:model="user_owner_id" :options="$users" />
                    <x-mary-select label="{{ ucfirst(__('laravel-crm::lang.who_is_responsible')) }}" wire:model="user_assigned_id" :options="$users" />
                </div>
                <x-slot:actions>
                    <x-mary-button wire:click="cancel" label="{{ ucfirst(__('laravel-crm::lang.cancel')) }}" type="button" />
                    @can('edit crm tasks')
                        <x-mary-button label="{{ ucfirst(__('laravel-crm::lang.save_changes')) }}" class="btn-primary text-white" type="submit" spinner="update" />
                    @endcan
                </x-slot:actions>
            </x-mary-form>
        @else
            @if($task->description)
                {{-- Typed into a plain textarea: escaped, with its line breaks kept. --}}
                <div>{!! nl2br(e($task->description)) !!}</div>
            @endif
            <div class="flex flex-row flex-wrap gap-x-2 gap-y-1">
                @if($task->ownerUser)
                    <small class="min-w-0 wrap-anywhere">{{ ucfirst(__('laravel-crm::lang.requested_by')) }} <a href="{{ route('laravel-crm.users.show', $task->ownerUser) }}" class="link link-hover link-primary">{{ $task->ownerUser->name }}</a></small>
                @endif
                @if($task->ownerUser && $task->assignedToUser)
                    <small>|</small>
                @endif
                @if($task->assignedToUser)
                    <small class="min-w-0 wrap-anywhere">{{ ucfirst(__('laravel-crm::lang.assigned_to')) }} <a href="{{ route('laravel-crm.users.show', $task->assignedToUser) }}" class="link link-hover link-primary">{{ $task->assignedToUser->name }}</a></small>
                @endif
            </div>

            @can('delete crm tasks')
                <dialog id="modalDeleteTaskItem{{ $task->id }}-{{ $this->getId() }}" class="modal">
                    <div class="modal-box text-left">
                        <h3 class="text-lg font-bold">Delete task?</h3>
                        <p class="py-4">You're about to delete this task. This action cannot be reversed.</p>
                        <div class="modal-action">
                            <form method="dialog">
                                <button class="btn">{{ ucfirst(__('laravel-crm::lang.cancel')) }}</button>
                                <button wire:click="delete" class="btn btn-error text-white">{{ ucfirst(__('laravel-crm::lang.delete')) }}</button>
                            </form>
                        </div>
                    </div>
                </dialog>
            @endcan
        @endif
    </div>
</x-mary-card>

