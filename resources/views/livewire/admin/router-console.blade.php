<div>
    <div class="flex flex-col gap-3 md:flex-row md:items-end md:justify-between">
        <div class="min-w-0 flex-1">
            <label class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Command') }}</label>
            <flux:input wire:model="command" wire:keydown.enter="run" size="sm" class="font-mono" placeholder="{{ __('/interface print') }}" />
        </div>
        <flux:button type="button" wire:click="run" variant="primary" size="sm" icon="play" wire:loading.attr="disabled" wire:target="run">
            <span wire:loading.remove wire:target="run">{{ __('Run') }}</span>
            <span wire:loading wire:target="run">{{ __('Running...') }}</span>
        </flux:button>
    </div>

    <div class="mt-3 flex flex-wrap gap-2">
        @foreach ([
            '/system resource print',
            '/interface print',
            '/ip hotspot active print',
            '/ppp active print',
            '/ip address print',
        ] as $example)
            <button type="button" wire:click="$set('command', '{{ $example }}')" class="rounded-full border border-zinc-200 dark:border-zinc-700 px-3 py-1 font-mono text-xs text-zinc-600 dark:text-zinc-400 hover:bg-zinc-50 dark:hover:bg-zinc-800">{{ $example }}</button>
        @endforeach
    </div>

    <p class="mt-3 text-xs text-zinc-500 dark:text-zinc-400">{{ __('Read-only here: only') }} <code>{{ __('print') }}</code> {{ __('commands are accepted by this box specifically. Add filters with') }} <code>{{ __('where field=value') }}</code>{{ __('. For write commands (add/set/remove), use "Run a write script" below.') }}</p>

    @if ($error)
        <div class="mt-4 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ $error }}
        </div>
    @elseif ($hasRun && empty($rows))
        <p class="mt-4 py-6 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('No rows returned for') }} <code class="font-mono">{{ $path }}</code>.</p>
    @elseif (! empty($rows))
        <div class="mt-4 overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
            <table class="w-full min-w-max text-left text-sm">
                <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                    <tr>
                        @foreach ($columns as $column)
                            <th class="whitespace-nowrap px-4 py-2 font-medium">{{ $column }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($rows as $row)
                        <tr>
                            @foreach ($columns as $column)
                                <td class="whitespace-nowrap px-4 py-2 font-mono text-xs">{{ $row[$column] ?? '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <details class="mt-6 group rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800">
        <summary class="cursor-pointer select-none px-3 py-2 text-xs font-medium text-zinc-600 dark:text-zinc-400 hover:text-zinc-900 dark:hover:text-zinc-100">
            {{ __('Run a write script (add/set/remove) -- super admin only') }}
        </summary>
        <div class="border-t border-zinc-200 dark:border-zinc-700 px-3 py-3">
            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                {{ __('Runs the text below exactly as pasted on the router\'s own terminal -- not limited to') }} <code>{{ __('print') }}</code>{{ __(', so this can add/set/remove real configuration. Uses the same temporary-script upload-run-remove mechanism the "Push Fresh Infrastructure Script" button already uses, over this router\'s own API connection.') }}
            </p>
            <textarea
                wire:model="writeScript"
                rows="4"
                placeholder="{{ __('/interface bridge port set [find interface=ether3] hw=no') }}"
                class="mt-3 w-full rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-3 py-2 font-mono text-xs"
            ></textarea>
            <div class="mt-3">
                <flux:button type="button" wire:click="confirmRunWriteScript" variant="danger" size="sm">
                    {{ __('Run write script') }}
                </flux:button>
            </div>

            @if ($writeScriptError)
                <div class="mt-3 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ $writeScriptError }}
                </div>
            @elseif ($writeScriptSuccessMessage)
                <div class="mt-3 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $writeScriptSuccessMessage }}
                </div>
            @endif
        </div>
    </details>

    <flux:modal wire:model.self="showRunWriteScriptModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Run this write script on the live router?') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This runs immediately and directly changes the router\'s configuration. There is no undo beyond re-running another script.') }}</flux:text>
                <pre class="mt-3 max-h-48 overflow-auto rounded-md border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 px-3 py-2 font-mono text-xs">{{ $writeScript }}</pre>
            </div>
            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showRunWriteScriptModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" wire:click="runWriteScript" wire:loading.attr="disabled" wire:target="runWriteScript">
                    <span wire:loading.remove wire:target="runWriteScript">{{ __('Yes, run it') }}</span>
                    <span wire:loading wire:target="runWriteScript">{{ __('Running...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
