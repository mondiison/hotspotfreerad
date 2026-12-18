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

        {{-- Phase 3 (2026-12-18): structured design editor. Fixed options
             only -- no free-form HTML -- so the payment and login forms on
             the portal always keep working. --}}
        <section class="space-y-5 rounded-lg border border-zinc-200 p-5 dark:border-zinc-700">
            <div>
                <h2 class="text-base font-semibold">Design</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Personalise the login page on top of the template above. Use "Preview" on the mobile app or open your portal to see it.</p>
            </div>

            @if ($designSavedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">{{ $designSavedMessage }}</div>
            @endif

            @unless ($designUnlocked)
                <p class="rounded-md border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-800 dark:border-indigo-900 dark:bg-indigo-950 dark:text-indigo-200">The design editor isn't included in your current plan.</p>
            @endunless
            <flux:error name="design" />

            <div class="grid gap-5 md:grid-cols-2">
                <div>
                    <flux:label>Background photo</flux:label>
                    <div class="mt-2 flex items-center gap-3">
                        @if ($backgroundUrl)
                            <img src="{{ $backgroundUrl }}" alt="Current background" class="h-16 w-28 rounded-md border border-zinc-200 object-cover dark:border-zinc-700">
                            <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeBackground">Remove</flux:button>
                        @else
                            <span class="text-sm text-zinc-500 dark:text-zinc-400">None, the template colour is used.</span>
                        @endif
                    </div>
                    <div class="mt-2">
                        <flux:input type="file" wire:model="background" accept="image/png,image/jpeg,image/webp" :disabled="! $designUnlocked" />
                        <flux:description>Resized and compressed automatically so the page loads fast before customers are online.</flux:description>
                        <flux:error name="background" />
                    </div>
                </div>

                <flux:field>
                    <flux:label>Photo darkening / lightening: {{ $design['overlay'] }}%</flux:label>
                    <input type="range" min="0" max="90" step="5" wire:model.live="design.overlay" class="mt-3 w-full accent-zinc-900 dark:accent-zinc-100" @disabled(! $designUnlocked)>
                    <flux:description>Higher keeps text readable over busy photos.</flux:description>
                </flux:field>

                <flux:field>
                    <flux:label>Card style</flux:label>
                    <flux:select wire:model="design.card_style" :disabled="! $designUnlocked">
                        <flux:select.option value="solid">Solid</flux:select.option>
                        <flux:select.option value="glass">Glass (see-through)</flux:select.option>
                        <flux:select.option value="outline">Outline</flux:select.option>
                    </flux:select>
                </flux:field>

                <flux:field>
                    <flux:label>Button colour</flux:label>
                    <div class="flex items-center gap-3">
                        <input type="color" wire:model.live="design.accent_color" class="h-10 w-14 cursor-pointer rounded border border-zinc-200 dark:border-zinc-700" @disabled(! $designUnlocked)>
                        <flux:button size="sm" variant="ghost" wire:click="$set('design.accent_color', '')">Use brand colour</flux:button>
                    </div>
                    <flux:error name="design.accent_color" />
                </flux:field>

                <flux:field>
                    <flux:label>Font</flux:label>
                    <flux:select wire:model="design.font" :disabled="! $designUnlocked">
                        @foreach ($fonts as $fontKey => $fontLabel)
                            <flux:select.option value="{{ $fontKey }}">{{ $fontLabel }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </flux:field>

                <flux:field>
                    <flux:label>Heading</flux:label>
                    <flux:input wire:model="design.heading" placeholder="Choose internet access" maxlength="80" :disabled="! $designUnlocked" />
                </flux:field>

                <flux:field>
                    <flux:label>Voucher box position</flux:label>
                    <flux:select wire:model="design.voucher_position" :disabled="! $designUnlocked">
                        <flux:select.option value="top">Above the plans</flux:select.option>
                        <flux:select.option value="bottom">Below the plans</flux:select.option>
                    </flux:select>
                </flux:field>

                <div class="space-y-3">
                    <flux:checkbox wire:model="design.show_voucher_box" label="Show the voucher box" :disabled="! $designUnlocked" />
                    <flux:checkbox wire:model="design.show_banner" label="Show the banner images" :disabled="! $designUnlocked" />
                    <flux:description>The voucher box always shows when online payments are off, since it's the only way in.</flux:description>
                </div>
            </div>

            <flux:button type="button" variant="primary" wire:click="saveDesign" wire:loading.attr="disabled" wire:target="saveDesign" :disabled="! $designUnlocked">
                Save design
            </flux:button>
        </section>
    @endif
</div>
