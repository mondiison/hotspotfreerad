<div>
    @if ($savedMessage)
        <div class="mb-4 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ $savedMessage }}
        </div>
    @endif

    <form wire:submit.prevent="save" class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
        <div class="space-y-6">
            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Public Page Copy') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('These values control your public page: :url', ['url' => $tenant->publicUrl()]) }}</p>
                </div>

                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <flux:color-picker
                            wire:model.live="brand_color"
                            label="{{ __('Brand color') }}"
                            format="hex"
                            copyable
                            :swatches="['#0f766e', '#2563eb', '#7c3aed', '#dc2626', '#f59e0b', '#16a34a', '#0891b2', '#111827']"
                        />
                        <flux:error name="brand_color" />
                    </div>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Hero tagline') }}</flux:label>
                        <flux:input wire:model.blur="public_site_tagline" icon="sparkles" placeholder="{{ __('Fast internet access for daily users.') }}" />
                        <flux:error name="public_site_tagline" />
                    </flux:field>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('About this business') }}</flux:label>
                        <flux:textarea wire:model.blur="public_site_about" rows="5" placeholder="{{ __('Describe your hotspot locations, support promise, or coverage area.') }}" />
                        <flux:error name="public_site_about" />
                    </flux:field>
                </div>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Media') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Upload public-facing images. Use compressed JPG, PNG, or WebP files under 4MB each.') }}</p>
                </div>

                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Logo image') }}</flux:label>
                        <flux:input type="file" wire:model="logo_image" accept="image/*" />
                        <flux:description>{{ __('Best size: square PNG or JPG. This appears on the public site, captive portal, checkout, and tenant login.') }}</flux:description>
                        <flux:error name="logo_image" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Hero image') }}</flux:label>
                        <flux:input type="file" wire:model="hero_image" accept="image/*" />
                        <flux:description>{{ __('Best size: 1600x1000. This appears in the first screen.') }}</flux:description>
                        <flux:error name="hero_image" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Flyer image') }}</flux:label>
                        <flux:input type="file" wire:model="flyer_image" accept="image/*" />
                        <flux:description>{{ __('Use for promos, offers, or branch announcements.') }}</flux:description>
                        <flux:error name="flyer_image" />
                    </flux:field>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Slider images') }}</flux:label>
                        <flux:input type="file" wire:model="slider_images" accept="image/*" multiple />
                        <flux:description>{{ __('Upload up to 5 images. New uploads replace the existing slider set.') }}</flux:description>
                        <flux:error name="slider_images" />
                        <flux:error name="slider_images.*" />
                    </flux:field>
                </div>

                <div wire:loading wire:target="logo_image,hero_image,flyer_image,slider_images" class="mt-4 rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
                    {{ __('Uploading media...') }}
                </div>

                <div class="mt-5 grid gap-3 md:grid-cols-3">
                    @if ($tenant->logo_image_path)
                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 p-3">
                            <flux:checkbox wire:model.live="remove_logo_image" label="{{ __('Remove logo image') }}" />
                        </div>
                    @endif

                    @if ($tenant->hero_image_path)
                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 p-3">
                            <flux:checkbox wire:model.live="remove_hero_image" label="{{ __('Remove hero image') }}" />
                        </div>
                    @endif

                    @if ($tenant->flyer_image_path)
                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 p-3">
                            <flux:checkbox wire:model.live="remove_flyer_image" label="{{ __('Remove flyer image') }}" />
                        </div>
                    @endif

                    @if ($tenant->public_site_slides)
                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 p-3">
                            <flux:checkbox wire:model.live="clear_slider_images" label="{{ __('Clear slider images') }}" />
                        </div>
                    @endif
                </div>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
                <h2 class="text-base font-semibold">{{ __('Customer Contact') }}</h2>

                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Contact phone') }}</flux:label>
                        <flux:input wire:model.blur="contact_phone" icon="phone" placeholder="{{ __('Phone number with country code') }}" />
                        <flux:error name="contact_phone" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Contact email') }}</flux:label>
                        <flux:input type="email" wire:model.blur="contact_email" icon="envelope" placeholder="support@example.com" />
                        <flux:error name="contact_email" />
                    </flux:field>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Contact address') }}</flux:label>
                        <flux:textarea wire:model.blur="contact_address" rows="3" placeholder="{{ __('Shop address or coverage area customers should recognize.') }}" />
                        <flux:error name="contact_address" />
                    </flux:field>
                </div>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
                <h2 class="text-base font-semibold">{{ __('Country & Currency') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Your prices, reports and receipts use this currency. Times are shown in your time zone.') }}</p>

                <div class="mt-5 grid gap-5 md:grid-cols-3">
                    <x-admin.tenant-locale-fields :country="$country" :currency-locked="$currencyLocked" :locked-currency="$currency" />
                </div>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
                <h2 class="text-base font-semibold">{{ __('Voucher Codes') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ __('A customer who buys a voucher for later use (instead of granting their own device access)') }}
                    {{ __('gets an auto-generated code shaped by these two settings. Leave blank to keep the defaults.') }}
                </p>

                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Code prefix') }}</flux:label>
                        <flux:input wire:model.blur="buy_voucher_prefix" placeholder="{{ __('BUY') }}" maxlength="10" />
                        <flux:description>{{ __('Letters and numbers only, e.g. "BUY" produces codes like BUY7K2P9QX4.') }}</flux:description>
                        <flux:error name="buy_voucher_prefix" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Code length') }}</flux:label>
                        <flux:input type="number" min="6" max="16" wire:model.blur="buy_voucher_code_length" />
                        <flux:description>{{ __('The random part after the prefix -- 6 to 16 characters.') }}</flux:description>
                        <flux:error name="buy_voucher_code_length" />
                    </flux:field>
                </div>
            </section>

            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save,logo_image,hero_image,flyer_image,slider_images">
                    <span wire:loading.remove wire:target="save">{{ __('Save Brand') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                </flux:button>
                <flux:button href="{{ $tenant->publicUrl() }}" target="_blank" variant="outline" icon="arrow-top-right-on-square">{{ __('Preview public site') }}</flux:button>
            </div>
        </div>

        <aside class="space-y-4">
            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5">
                <h2 class="text-base font-semibold">{{ __('Current Preview') }}</h2>
                <div class="mt-4 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <div class="p-4 text-white" style="background-color: {{ $brand_color }}">
                        <div class="flex items-center gap-3">
                            @if ($tenant->logo_image_path)
                                <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($tenant->logo_image_path) }}" alt="{{ $tenant->company_name }} logo" class="h-10 w-10 rounded-md bg-white dark:bg-zinc-900 object-cover">
                            @else
                                <span class="grid h-10 w-10 place-items-center rounded-md bg-white/15 text-sm font-semibold">{{ str($tenant->company_name)->substr(0, 1)->upper() }}</span>
                            @endif
                            <p class="text-sm font-medium">{{ $tenant->company_name }}</p>
                        </div>
                        <p class="mt-6 text-2xl font-semibold">{{ $public_site_tagline ?: 'Simple, reliable internet access.' }}</p>
                    </div>
                    <div class="bg-zinc-50 dark:bg-zinc-800 p-4 text-sm text-zinc-600 dark:text-zinc-400">
                        {{ __('This color accents the public page buttons, logo mark, and feature highlights.') }}
                    </div>
                </div>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5">
                <h2 class="text-base font-semibold">{{ __('Saved Media') }}</h2>
                <div class="mt-4 space-y-4 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-zinc-500 dark:text-zinc-400">{{ __('Logo image') }}</span>
                        <flux:badge :color="$tenant->logo_image_path ? 'emerald' : 'zinc'" size="sm">{{ $tenant->logo_image_path ? 'Uploaded' : 'Not set' }}</flux:badge>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-zinc-500 dark:text-zinc-400">{{ __('Hero image') }}</span>
                        <flux:badge :color="$tenant->hero_image_path ? 'emerald' : 'zinc'" size="sm">{{ $tenant->hero_image_path ? 'Uploaded' : 'Not set' }}</flux:badge>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-zinc-500 dark:text-zinc-400">{{ __('Flyer image') }}</span>
                        <flux:badge :color="$tenant->flyer_image_path ? 'emerald' : 'zinc'" size="sm">{{ $tenant->flyer_image_path ? 'Uploaded' : 'Not set' }}</flux:badge>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-zinc-500 dark:text-zinc-400">{{ __('Slider images') }}</span>
                        <flux:badge color="zinc" size="sm">{{ count($tenant->public_site_slides ?? []) }}</flux:badge>
                    </div>
                </div>
            </section>

            <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 text-sm text-zinc-600 dark:text-zinc-400">
                <h2 class="text-base font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Branding Guide') }}</h2>
                <p class="mt-3">{{ __('Use a clear logo, one strong brand color, and customer-ready copy that matches the Wi-Fi location.') }}</p>
                <p class="mt-2">{{ __('Hero and flyer images should show the real venue, product, offer, or support promise customers will recognize.') }}</p>
            </section>
        </aside>
    </form>
</div>
