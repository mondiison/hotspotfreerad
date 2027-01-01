<div>
    <div class="mb-4 flex items-center justify-between gap-3">
        <p class="text-sm text-zinc-500 dark:text-zinc-400">{!! __('Published models appear on the landing page and give early warnings during zero-touch setup. "Board name" must match what RouterOS reports (e.g. :example); punctuation and case are ignored.', ['example' => '<code>hAP ax^2</code>']) !!}</p>
        <flux:button variant="primary" icon="plus" wire:click="create">{{ __('Add model') }}</flux:button>
    </div>

    @if ($savedMessage)
        <div class="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">{{ $savedMessage }}</div>
    @endif

    <div class="grid gap-4 grid-cols-[repeat(auto-fill,minmax(240px,1fr))]">
        @forelse ($models as $model)
            <div class="flex flex-col rounded-lg border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex h-32 items-center justify-center rounded-md bg-zinc-50 dark:bg-zinc-800">
                    @if ($model->imageUrl())
                        <img src="{{ $model->imageUrl() }}" alt="{{ $model->name }}" class="max-h-28 object-contain">
                    @else
                        <flux:icon.signal class="size-10 text-zinc-400" />
                    @endif
                </div>
                <div class="mt-3 flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="truncate font-semibold">{{ $model->name }}</p>
                        <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $model->board_name ?: 'No board name' }}{{ $model->tier ? ' · '.$model->tier : '' }}</p>
                    </div>
                    <flux:badge size="sm" :color="$model->is_published ? 'emerald' : 'zinc'">{{ $model->is_published ? 'Published' : 'Hidden' }}</flux:badge>
                </div>
                <div class="mt-2 flex flex-wrap gap-1">
                    @if ($model->ethernet_ports)<flux:badge size="sm">{{ $model->ethernet_ports }} ports</flux:badge>@endif
                    @if ($model->wifi)<flux:badge size="sm">{{ $model->wifi }}</flux:badge>@endif
                    @if ($model->supports_zerotier)<flux:badge size="sm" color="sky">ZeroTier</flux:badge>@endif
                    @if ($model->needs_device_mode_unlock)<flux:badge size="sm" color="amber">Device-mode unlock</flux:badge>@endif
                </div>
                <div class="mt-auto flex gap-2 pt-4">
                    <flux:button size="sm" variant="outline" icon="pencil-square" wire:click="edit({{ $model->id }})">{{ __('Edit') }}</flux:button>
                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="delete({{ $model->id }})" wire:confirm="Remove {{ $model->name }} from the catalog?">{{ __('Remove') }}</flux:button>
                </div>
            </div>
        @empty
            <p class="py-10 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No router models yet.') }}</p>
        @endforelse
    </div>

    <flux:modal wire:model.self="showFormModal" class="md:w-2xl" variant="flyout">
        <form wire:submit.prevent="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? 'Edit router model' : 'Add router model' }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="name" label="{{ __('Display name') }}" placeholder="{{ __('hAP ax²') }}" />
                <flux:input wire:model="board_name" label="{{ __('RouterOS board name') }}" placeholder="{{ __('hAP ax^2') }}" />
                <flux:input wire:model="tier" label="{{ __('Tier') }}" placeholder="{{ __('Home, Business, Enterprise') }}" />
                <flux:input wire:model="ethernet_ports" type="number" label="{{ __('Ethernet ports') }}" />
                <flux:input wire:model="wifi" label="{{ __('Wi-Fi') }}" placeholder="{{ __('2.4 + 5 GHz, or None') }}" />
                <flux:input wire:model="min_routeros" label="{{ __('Minimum RouterOS') }}" placeholder="7.12" />
                <flux:input wire:model="sort_order" type="number" label="{{ __('Sort order') }}" />
            </div>
            <flux:checkbox wire:model="supports_zerotier" label="{{ __('Supports ZeroTier (ARM/ARM64)') }}" />
            <flux:checkbox wire:model="needs_device_mode_unlock" label="{{ __('Ships with hotspot locked (device-mode)') }}" />
            <flux:checkbox wire:model="is_published" label="{{ __('Show on the landing page') }}" />
            <flux:textarea wire:model="notes" label="{{ __('Notes') }}" rows="3" />
            <div>
                <flux:input type="file" wire:model="image" accept="image/png,image/jpeg,image/webp" label="{{ __('Photo (PNG, JPG or WebP, max 2 MB)') }}" />
                @if ($editingId)
                    <div class="mt-2"><flux:checkbox wire:model="remove_image" label="{{ __('Remove current photo') }}" /></div>
                @endif
            </div>
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
