<div class="space-y-6">
    @if ($savedMessage)
        <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">
            {{ $savedMessage }}
        </div>
    @endif

    @if ($shops->isEmpty())
        <p class="text-sm text-zinc-500 dark:text-zinc-400">You don't have a shop yet -- create one first.</p>
    @else
        @if ($shops->count() > 1)
            <flux:field>
                <flux:label>Shop</flux:label>
                <flux:select wire:model.live="shopId">
                    @foreach ($shops as $shop)
                        <flux:select.option value="{{ $shop->id }}">{{ $shop->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </flux:field>
        @endif

        @unless ($premiumUnlocked)
            <div class="rounded-md border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-800 dark:border-indigo-900 dark:bg-indigo-950 dark:text-indigo-200">
                Your current plan includes the free "Classic Dark" template, with a "Powered by {{ config('app.name') }}" link in the footer. Upgrade your platform billing plan to unlock every other template and remove that footer link.
            </div>
        @endunless

        <flux:error name="hotspot_template" />

        <div class="grid gap-4 sm:grid-cols-2">
            @foreach ($templates as $key => $template)
                @php
                    $locked = $template['is_premium'] && ! $premiumUnlocked;
                    $selected = $hotspot_template === $key;
                @endphp
                <button
                    type="button"
                    wire:click="selectTemplate('{{ $key }}')"
                    class="rounded-lg border p-4 text-left transition {{ $selected ? 'border-zinc-950 ring-1 ring-zinc-950 dark:border-zinc-100 dark:ring-zinc-100' : 'border-zinc-200 dark:border-zinc-700' }}"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-semibold text-zinc-950 dark:text-zinc-100">{{ $template['label'] }}</span>
                        @if ($template['is_premium'])
                            <flux:badge size="sm" :color="$locked ? 'zinc' : 'indigo'" :icon="$locked ? 'lock-closed' : null">
                                {{ $locked ? 'Locked' : 'Premium' }}
                            </flux:badge>
                        @else
                            <flux:badge size="sm" color="emerald">Free</flux:badge>
                        @endif
                    </div>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $template['description'] }}</p>
                    @if ($selected)
                        <p class="mt-2 text-xs font-medium text-zinc-950 dark:text-zinc-100">Currently selected</p>
                    @endif
                </button>
            @endforeach
        </div>

        <section class="rounded-lg border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800">
            <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">Footer</h2>
            <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                Every template shows "Powered by {{ config('app.name') }}" at the bottom of the login page, linking to {{ config('app.name') }}'s own website. Premium plans can remove this.
            </p>
            <div class="mt-3" @unless ($poweredByRemovable) title="Upgrade your plan to remove the footer link" @endunless>
                <flux:checkbox wire:model="hide_powered_by" label="Hide the \"Powered by\" footer link" :disabled="! $poweredByRemovable" />
            </div>
        </section>

        <flux:button type="button" variant="primary" wire:click="save" wire:loading.attr="disabled" wire:target="save">
            Save
        </flux:button>
    @endif
</div>
