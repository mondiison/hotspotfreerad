<div>
    <div class="mb-4 flex items-center justify-between gap-3">
        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Only real testimonials, published with the person\'s agreement, appear on the landing page. The section hides itself when there are none.') }}</p>
        <div class="flex shrink-0 flex-wrap gap-2">
            <flux:button variant="primary" icon="paper-airplane" wire:click="openRequest">{{ __('Request testimonial') }}</flux:button>
            <flux:button icon="plus" wire:click="create">{{ __('Add one yourself') }}</flux:button>
        </div>
    </div>

    @if ($savedMessage)
        <div class="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">{{ $savedMessage }}</div>
    @endif

    <div class="grid gap-4 md:grid-cols-2">
        @forelse ($testimonials as $testimonial)
            <div class="rounded-lg border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                @if ($testimonial->rating)
                    <p class="mb-1 text-amber-400" aria-label="{{ $testimonial->rating }} out of 5">{{ str_repeat('★', $testimonial->rating) }}<span class="text-zinc-300 dark:text-zinc-600">{{ str_repeat('★', 5 - $testimonial->rating) }}</span></p>
                @endif
                <p class="text-sm leading-6">&ldquo;{{ $testimonial->quote }}&rdquo;</p>
                @if ($testimonial->testimonial_request_id)
                    <p class="mt-2 text-xs text-sky-700 dark:text-sky-300">Written by the customer from a request link{{ $testimonial->is_published ? '' : ', waiting for your review' }}.</p>
                @endif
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
                    <flux:button size="sm" variant="outline" icon="pencil-square" wire:click="edit({{ $testimonial->id }})">{{ __('Edit') }}</flux:button>
                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="delete({{ $testimonial->id }})" wire:confirm="Remove this testimonial?">{{ __('Remove') }}</flux:button>
                </div>
            </div>
        @empty
            <p class="py-10 text-center text-sm text-zinc-500 dark:text-zinc-400 md:col-span-2">{{ __('No testimonials yet.') }}</p>
        @endforelse
    </div>

    @if ($requests->isNotEmpty())
        <div class="mt-8">
            <h3 class="text-sm font-semibold">{{ __('Sent requests') }}</h3>
            <div class="mt-3 overflow-x-auto rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <table class="min-w-full text-sm">
                    <thead class="text-left text-xs text-zinc-500 dark:text-zinc-400">
                        <tr><th class="px-4 py-2">{{ __('Sent to') }}</th><th class="px-4 py-2">{{ __('Sent') }}</th><th class="px-4 py-2">{{ __('Status') }}</th><th class="px-4 py-2"></th></tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($requests as $sent)
                            <tr wire:key="request-{{ $sent->id }}">
                                <td class="px-4 py-2">
                                    {{ $sent->recipient_name ?: ($sent->tenant?->company_name ?? 'Link only') }}
                                    @if ($sent->recipient_email)<span class="block text-xs text-zinc-500">{{ $sent->recipient_email }}</span>@endif
                                </td>
                                <td class="px-4 py-2 text-xs text-zinc-500">{{ $sent->created_at->diffForHumans() }}</td>
                                <td class="px-4 py-2">
                                    @switch($sent->status())
                                        @case('submitted') <flux:badge size="sm" color="emerald">Answered</flux:badge> @break
                                        @case('revoked') <flux:badge size="sm" color="zinc">Cancelled</flux:badge> @break
                                        @case('expired') <flux:badge size="sm" color="zinc">Expired</flux:badge> @break
                                        @default <flux:badge size="sm" color="amber">Waiting</flux:badge>
                                    @endswitch
                                </td>
                                <td class="px-4 py-2 text-right">
                                    @if ($sent->status() === 'pending')
                                        <div class="flex justify-end gap-1">
                                            <flux:button size="xs" variant="ghost" icon="clipboard-document" x-on:click="window.copyText(@js($sent->url()))">{{ __('Copy link') }}</flux:button>
                                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="revokeRequest({{ $sent->id }})" wire:confirm="Cancel this link? It will stop working.">{{ __('Cancel') }}</flux:button>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <flux:modal wire:model.self="showRequestModal" class="md:w-xl">
        @if ($lastRequestUrl)
            <div class="space-y-4">
                <flux:heading size="lg">{{ __('Link ready') }}</flux:heading>
                <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $savedMessage }}</p>
                <div class="flex gap-2">
                    <input type="text" readonly value="{{ $lastRequestUrl }}" class="min-w-0 flex-1 rounded-md border border-zinc-300 bg-zinc-50 px-3 py-2 font-mono text-xs dark:border-zinc-700 dark:bg-zinc-800" x-on:focus="$el.select()">
                    <flux:button icon="clipboard-document" x-on:click="window.copyText(@js($lastRequestUrl))">{{ __('Copy') }}</flux:button>
                </div>
                <flux:button icon="chat-bubble-left-right" href="https://wa.me/?text={{ rawurlencode('Would you share a few words about '.config('app.name').'? It takes a minute: '.$lastRequestUrl) }}" target="_blank">{{ __('Send on WhatsApp') }}</flux:button>
                <div class="flex justify-end">
                    <flux:button variant="primary" wire:click="$set('showRequestModal', false)">{{ __('Done') }}</flux:button>
                </div>
            </div>
        @else
            <form wire:submit.prevent="sendRequest" class="space-y-4">
                <flux:heading size="lg">{{ __('Request a testimonial') }}</flux:heading>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('They get a one-time link to write it themselves. It comes back here as a draft for you to review before anything is published.') }}</p>
                <flux:select wire:model.live="request_tenant_id" label="{{ __('Tenant (optional)') }}">
                    <flux:select.option value="">{{ __('Someone else / link only') }}</flux:select.option>
                    @foreach ($tenants as $tenant)
                        <flux:select.option value="{{ $tenant->id }}">{{ $tenant->company_name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="request_name" label="{{ __('Name') }}" />
                <flux:input wire:model="request_email" type="email" label="{{ __('Email (optional)') }}" description="{{ __('Leave blank to just get a link to send on WhatsApp or SMS. A chosen tenant\'s admins also get it in their notifications.') }}" />
                <div class="flex justify-end gap-2">
                    <flux:button type="button" variant="ghost" wire:click="$set('showRequestModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary">{{ __('Create link') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal wire:model.self="showFormModal" class="md:w-2xl" variant="flyout">
        <form wire:submit.prevent="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? 'Edit testimonial' : 'Add testimonial' }}</flux:heading>
            <flux:textarea wire:model="quote" label="{{ __('Quote') }}" rows="4" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="author_name" label="{{ __('Name') }}" />
                <flux:input wire:model="business_name" label="{{ __('Business') }}" />
                <flux:input wire:model="city" label="{{ __('City') }}" />
                <flux:input wire:model="sort_order" type="number" label="{{ __('Sort order') }}" />
                <flux:select wire:model="rating" label="{{ __('Rating') }}">
                    <flux:select.option value="">{{ __('No rating') }}</flux:select.option>
                    @foreach ([5, 4, 3, 2, 1] as $stars)
                        <flux:select.option value="{{ $stars }}">{{ $stars }} {{ $stars === 1 ? 'star' : 'stars' }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:checkbox wire:model="has_consent" label="{{ __('This person agreed to be quoted publicly') }}" />
            <flux:error name="has_consent" />
            <flux:checkbox wire:model="is_published" label="{{ __('Show on the landing page') }}" />
            <div>
                <flux:input type="file" wire:model="photo" accept="image/png,image/jpeg,image/webp" label="{{ __('Photo (optional, max 2 MB)') }}" />
                @if ($editingId)
                    <div class="mt-2"><flux:checkbox wire:model="remove_photo" label="{{ __('Remove current photo') }}" /></div>
                @endif
            </div>
            <div class="flex justify-end gap-2">
                <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
