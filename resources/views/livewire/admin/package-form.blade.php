<div class="grid gap-6 xl:grid-cols-[1fr_380px]">
    <form wire:submit="save" class="relative rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6">
        <div wire:loading.flex wire:target="save" class="absolute inset-0 z-10 hidden items-center justify-center rounded-lg bg-white/70 backdrop-blur-[1px]">
            <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-4 py-3 text-sm font-medium text-zinc-700 dark:text-zinc-300 shadow-sm">
                {{ __('Saving and syncing RADIUS profile...') }}
            </div>
        </div>

        <div class="grid gap-6">
            <section>
                <h2 class="text-base font-semibold">{{ __('Plan Basics') }}</h2>
                <div class="mt-4 grid gap-5 md:grid-cols-2">
                    <flux:field class="md:col-span-2">
                        <flux:label>{{ __('Shop') }}</flux:label>
                        <flux:select wire:model="shop_id" required>
                            <option value="">{{ __('Select shop') }}</option>
                            @foreach ($shops as $shop)
                                <option value="{{ $shop->id }}">{{ $shop->name }} / {{ $shop->tenant->company_name }}</option>
                            @endforeach
                        </flux:select>
                        <flux:description>{{ __('This package will appear only on routers attached to this shop.') }}</flux:description>
                        <flux:error name="shop_id" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Package name') }}</flux:label>
                        <flux:input wire:model.blur="name" icon="tag" placeholder="{{ __('Daily 5GB') }}" required />
                        <flux:description>{{ __('Customer-facing name. Examples: Daily 5GB, Weekly Unlimited, 30-Day Basic.') }}</flux:description>
                        <flux:error name="name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Service type') }}</flux:label>
                        <flux:select wire:model.live="service_type" required>
                            <option value="hotspot">{{ __('Hotspot captive portal') }}</option>
                            <option value="pppoe">{{ __('PPPoE subscriber') }}</option>
                            <option value="both">{{ __('Hotspot and PPPoE') }}</option>
                        </flux:select>
                        <flux:description>{{ __('Hotspot packages appear in the captive portal. PPPoE packages are for username/password subscriber accounts.') }}</flux:description>
                        <flux:error name="service_type" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('RADIUS group name') }}</flux:label>
                        <flux:input wire:model.blur="radius_group_name" icon="server-stack" placeholder="{{ __('Auto-generated if blank') }}" />
                        <flux:description>{{ __('Leave blank; it is set automatically.') }}</flux:description>
                        <flux:error name="radius_group_name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Price') }}</flux:label>
                        <flux:input type="number" step="0.01" min="1" wire:model.blur="price" icon="banknotes" placeholder="500" required />
                        <flux:description>{{ __('Amount customers pay for this plan. Online gateways usually require at least 1.00.') }}</flux:description>
                        <flux:error name="price" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Currency') }}</flux:label>
                        <flux:input wire:model="currency" readonly maxlength="3" class="uppercase" icon="currency-dollar" />
                        <flux:description>{{ __('Your account currency. Change it in Brand settings before your first sale.') }}</flux:description>
                        <flux:description>{{ __('Three-letter code. Example: NGN.') }}</flux:description>
                        <flux:error name="currency" />
                    </flux:field>
                </div>
            </section>

            <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                    <div>
                        <h2 class="text-base font-semibold">{{ __('Access Rules') }}</h2>
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                            @if ($service_type === 'pppoe')
                                {{ __('PPPoE customers get this speed on the router automatically.') }}
                            @elseif ($service_type === 'both')
                                {{ __('The same bandwidth profile applies to hotspot customers and PPPoE subscribers.') }}
                            @else
                                {{ __('Hotspot customers receive this bandwidth after successful captive portal login.') }}
                            @endif
                        </p>
                    </div>
                    <flux:badge :color="$service_type === 'pppoe' ? 'blue' : ($service_type === 'both' ? 'purple' : 'zinc')">
                        {{ $service_type === 'pppoe' ? 'PPPoE bandwidth' : ($service_type === 'both' ? 'Shared bandwidth' : 'Hotspot bandwidth') }}
                    </flux:badge>
                </div>
                <div class="mt-4 grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Uptime') }}</flux:label>
                        <flux:select wire:model.live="limit_uptime_seconds">
                            <option value="">{{ __('Choose a common duration') }}</option>
                            @foreach ([
                                3600 => '1 hour',
                                10800 => '3 hours',
                                21600 => '6 hours',
                                86400 => '1 day',
                                259200 => '3 days',
                                604800 => '7 days',
                                2592000 => '30 days',
                            ] as $seconds => $label)
                                <option value="{{ $seconds }}">{{ $label }}</option>
                            @endforeach
                        </flux:select>
                        <flux:input type="number" min="60" wire:model.blur="limit_uptime_seconds" placeholder="3600" class="mt-2" required />
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ([86400 => '1 day', 259200 => '3 days', 604800 => '7 days', 2592000 => '30 days'] as $seconds => $label)
                                <flux:button type="button" size="xs" wire:click="setPreset('limit_uptime_seconds', '{{ $seconds }}')">{{ $label }}</flux:button>
                            @endforeach
                        </div>
                        <flux:description>{{ __('Session duration in seconds. 1 day = 86400, 7 days = 604800, 30 days = 2592000.') }}</flux:description>
                        <flux:error name="limit_uptime_seconds" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Bandwidth / RADIUS rate limit') }}</flux:label>
                        <flux:input wire:model.blur="speed_limit_profile" icon="signal" placeholder="5M/5M" required />
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach (['2M/2M', '5M/5M', '5M/10M', '10M/20M', '20M/20M', '50M/50M'] as $speed)
                                <flux:button type="button" size="xs" wire:click="setPreset('speed_limit_profile', '{{ $speed }}')">{{ $speed }}</flux:button>
                            @endforeach
                        </div>
                        <flux:description>{{ __('Upload/download format. For PPPoE, MikroTik applies this as') }} <code>{{ __('Mikrotik-Rate-Limit') }}</code>{{ __('. Examples:') }} <code>2M/5M</code>, <code>5M/10M</code>, <code>10M/20M</code>.</flux:description>
                        <flux:error name="speed_limit_profile" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Hard data cap') }}</flux:label>
                        <flux:select wire:model.live="data_limit_bytes">
                            <option value="">{{ __('Unlimited data') }}</option>
                            @foreach ([
                                1073741824 => '1 GB',
                                2147483648 => '2 GB',
                                5368709120 => '5 GB',
                                10737418240 => '10 GB',
                                21474836480 => '20 GB',
                                53687091200 => '50 GB',
                                107374182400 => '100 GB',
                            ] as $bytes => $label)
                                <option value="{{ $bytes }}">{{ $label }}</option>
                            @endforeach
                        </flux:select>
                        <flux:input type="number" min="1" wire:model.blur="data_limit_bytes" placeholder="{{ __('Leave blank for unlimited') }}" class="mt-2" />
                        <div class="mt-2 flex flex-wrap gap-2">
                            <flux:button type="button" size="xs" wire:click="setPreset('data_limit_bytes', '')">{{ __('Unlimited') }}</flux:button>
                            @foreach ([5368709120 => '5GB', 10737418240 => '10GB', 21474836480 => '20GB', 53687091200 => '50GB'] as $bytes => $label)
                                <flux:button type="button" size="xs" wire:click="setPreset('data_limit_bytes', '{{ $bytes }}')">{{ $label }}</flux:button>
                            @endforeach
                        </div>
                        <flux:description>{{ __('Leave blank for unlimited. If set, the user is cut off when total upload + download reaches this byte value.') }}</flux:description>
                        <flux:error name="data_limit_bytes" />
                    </flux:field>
                </div>
            </section>

            <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                <h2 class="text-base font-semibold">{{ __('Fair Usage Policy') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Optional soft cap. Instead of cutting users off, throttle them after heavy usage.') }}</p>
                <div class="mt-4 grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('FUP threshold') }}</flux:label>
                        <flux:input type="number" min="1" wire:model.blur="fup_data_threshold_bytes" placeholder="{{ __('Leave blank for no FUP') }}" />
                        <div class="mt-2 flex flex-wrap gap-2">
                            <flux:button type="button" size="xs" wire:click="setPreset('fup_data_threshold_bytes', '')">{{ __('No FUP') }}</flux:button>
                            @foreach ([5368709120 => '5GB', 10737418240 => '10GB', 21474836480 => '20GB'] as $bytes => $label)
                                <flux:button type="button" size="xs" wire:click="setPreset('fup_data_threshold_bytes', '{{ $bytes }}')">{{ $label }}</flux:button>
                            @endforeach
                        </div>
                        <flux:description>{{ __('Byte value where throttling starts. Example: 20GB = 21474836480.') }}</flux:description>
                        <flux:error name="fup_data_threshold_bytes" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('FUP speed') }}</flux:label>
                        <flux:input wire:model.blur="fup_speed_limit_profile" icon="arrow-trending-down" placeholder="1M/1M" />
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach (['512K/512K', '1M/1M', '2M/2M'] as $speed)
                                <flux:button type="button" size="xs" wire:click="setPreset('fup_speed_limit_profile', '{{ $speed }}')">{{ $speed }}</flux:button>
                            @endforeach
                        </div>
                        <flux:description>{{ __('Speed after FUP threshold. Example: reduce a 10M/10M plan to 1M/1M.') }}</flux:description>
                        <flux:error name="fup_speed_limit_profile" />
                    </flux:field>
                </div>
            </section>

            <div class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
                <flux:checkbox wire:model.live="is_active" label="{{ __('Active and visible on the captive portal') }}" />
            </div>
        </div>

        <div class="mt-6 flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ __('Save Package') }}</span>
                <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
            </flux:button>
            <flux:button href="{{ route('admin.packages.index') }}" wire:navigate variant="outline">{{ __('Cancel') }}</flux:button>
        </div>
    </form>

    <aside class="space-y-4">
        @include('admin.partials.billing-usage', ['usage' => $billingUsage])

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-950 p-5 text-white">
            <h2 class="text-base font-semibold">{{ __('Plan Shape') }}</h2>
            <dl class="mt-4 space-y-3 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Visibility') }}</dt>
                    <dd>{{ $is_active ? ($service_type === 'pppoe' ? 'PPPoE ready' : 'Portal ready') : 'Hidden' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Service') }}</dt>
                    <dd>{{ ['hotspot' => 'Hotspot', 'pppoe' => 'PPPoE', 'both' => 'Both'][$service_type] ?? 'Hotspot' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Bandwidth') }}</dt>
                    <dd>{{ filled($speed_limit_profile) ? $speed_limit_profile : 'Not set' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Data mode') }}</dt>
                    <dd>{{ filled($data_limit_bytes) ? 'Hard cap' : 'Unlimited' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-400 dark:text-zinc-500">{{ __('Fair use') }}</dt>
                    <dd>{{ filled($fup_data_threshold_bytes) ? 'Throttle enabled' : 'Off' }}</dd>
                </div>
            </dl>
        </section>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5">
            <h2 class="text-base font-semibold">{{ __('Example Plans') }}</h2>
            <div class="mt-4 space-y-3 text-sm text-zinc-600 dark:text-zinc-400">
                <div class="rounded-md bg-zinc-50 dark:bg-zinc-800 p-3">
                    <p class="font-medium text-zinc-950 dark:text-zinc-100">{{ __('Daily 5GB') }}</p>
                    <p>{{ __('1 day, 5GB hard cap, 5M/5M speed.') }}</p>
                </div>
                <div class="rounded-md bg-zinc-50 dark:bg-zinc-800 p-3">
                    <p class="font-medium text-zinc-950 dark:text-zinc-100">{{ __('PPPoE Home Basic') }}</p>
                    <p>{{ __('30 days, unlimited data, 5M/10M bandwidth.') }}</p>
                </div>
                <div class="rounded-md bg-zinc-50 dark:bg-zinc-800 p-3">
                    <p class="font-medium text-zinc-950 dark:text-zinc-100">{{ __('30-Day Fair Use') }}</p>
                    <p>{{ __('30 days, unlimited data, throttle after 20GB to 1M/1M.') }}</p>
                </div>
            </div>
        </section>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5">
            <h2 class="text-base font-semibold">{{ __('Byte Cheatsheet') }}</h2>
            <dl class="mt-4 grid grid-cols-2 gap-2 text-sm">
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('1GB') }}</dt><dd class="font-mono">1073741824</dd>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('2GB') }}</dt><dd class="font-mono">2147483648</dd>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('5GB') }}</dt><dd class="font-mono">5368709120</dd>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('10GB') }}</dt><dd class="font-mono">10737418240</dd>
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('20GB') }}</dt><dd class="font-mono">21474836480</dd>
            </dl>
        </section>

        <section class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-5 text-sm text-zinc-600 dark:text-zinc-400">
            <h2 class="text-base font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Hard Cap vs FUP') }}</h2>
            <p class="mt-3"><strong class="text-zinc-950 dark:text-zinc-100">{{ __('Hard cap') }}</strong> {{ __('stops access when the data limit is reached.') }}</p>
            <p class="mt-2"><strong class="text-zinc-950 dark:text-zinc-100">{{ __('FUP') }}</strong> {{ __('keeps access alive but lowers speed after the threshold.') }}</p>
        </section>
    </aside>
</div>
