<div>
    <div class="mb-4 flex items-center justify-between gap-3">
        <p class="text-sm text-zinc-500 dark:text-zinc-400">Only real testimonials, published with the person's agreement, appear on the landing page. The section hides itself when there are none.</p>
        <flux:button variant="primary" icon="plus" wire:click="create">Add testimonial</flux:button>
    </div>

    @if ($savedMessage)
        <div class="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">{{ $savedMessage }}</div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        @forelse ($testimonials as $testimonial)
            <div class="rounded-lg border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <p class="text-sm leading-6">&ldquo;{{ $testimonial->quote }}&rdquo;</p>
                <div class="mt-3 flex items-center justify-between gap-2">
                    <div class="min-w-0">
                        <p class="truncate text-sm font-semibold">{{ $testimonial->author_name }}</p>
                        <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ collect([$testimonial->business_name, $testimonial->city])->filter()->implode(', ') }}</p>
                    </div>
                    <div class="flex shrink-0 gap-1">
                        <flux:badge size="sm" :color="$testimonial->has_consent ? 'emerald' : 'amber'">{{ $testimonial->has_consent ? 'Consent' : 'No consent' }}</flux:badge>
                        <flux:badge size="sm" :color="$testimonial->is_published ? 'emerald' : 'zinc'">{{ $testimonial->is_published ? 'Published' : 'Draft' }}</flux:badge>
                    </div>
                </div>
                <div class="mt-3 flex gap-2">
                    <flux:button size="sm" variant="outline" icon="pencil-square" wire:click="edit({{ $testimonial->id }})">Edit</flux:button>
                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="delete({{ $testimonial->id }})" wire:confirm="Remove this testimonial?">Remove</flux:button>
                </div>
            </div>
        @empty
            <p class="py-10 text-center text-sm text-zinc-500 dark:text-zinc-400 md:col-span-2">No testimonials yet.</p>
        @endforelse
    </div>

    <flux:modal wire:model.self="showFormModal" class="md:w-2xl" variant="flyout">
        <form wire:submit.prevent="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? 'Edit testimonial' : 'Add testimonial' }}</flux:heading>
            <flux:textarea wire:model="quote" label="Quote" rows="4" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="author_name" label="Name" />
                <flux:input wire:model="business_name" label="Business" />
                <flux:input wire:model="city" label="City" />
                <flux:input wire:model="sort_order" type="number" label="Sort order" />
            </div>
            <flux:checkbox wire:model="has_consent" label="This person agreed to be quoted publicly" />
            <flux:error name="has_consent" />
            <flux:checkbox wire:model="is_published" label="Show on the landing page" />
            <div>
                <flux:input type="file" wire:model="photo" accept="image/png,image/jpeg,image/webp" label="Photo (optional, max 2 MB)" />
                @if ($editingId)
                    <div class="mt-2"><flux:checkbox wire:model="remove_photo" label="Remove current photo" /></div>
                @endif
            </div>
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">Cancel</flux:button>
                <flux:button type="submit" variant="primary">Save</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
