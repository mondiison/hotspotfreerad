<form wire:submit="save" class="relative min-w-0 max-w-4xl rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-6 shadow-sm">
    <div wire:loading.flex wire:target="save,avatar,removeAvatar" class="absolute inset-0 z-10 hidden items-center justify-center rounded-lg bg-white/70 backdrop-blur-[1px]">
        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-4 py-3 text-sm font-medium text-zinc-700 dark:text-zinc-300 shadow-sm">
            {{ __('Saving profile...') }}
        </div>
    </div>

    @if ($savedMessage)
        <div class="mb-5 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ $savedMessage }}
        </div>
    @endif

    <div class="grid min-w-0 gap-6 [&>*]:min-w-0">
        <section>
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Account') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Update the name shown across the admin area.') }}</p>
                </div>

                <flux:badge :color="$user->isSuperAdmin() ? 'blue' : 'green'">
                    {{ $user->isSuperAdmin() ? 'Platform Admin' : 'Tenant Admin' }}
                </flux:badge>
            </div>

            <div class="mt-5 grid min-w-0 gap-5 lg:grid-cols-[220px_minmax(0,1fr)] [&>*]:min-w-0">
                <div
                    x-data="{
                        cameraActive: false,
                        capturedPreview: null,
                        cameraError: null,
                        async startCamera() {
                            this.cameraError = null;

                            if (! navigator.mediaDevices?.getUserMedia) {
                                this.cameraError = 'Camera capture is not supported by this browser.';

                                return;
                            }

                            try {
                                const stream = await navigator.mediaDevices.getUserMedia({
                                    video: { facingMode: 'user' },
                                    audio: false,
                                });

                                this.cameraActive = true;
                                this.$nextTick(() => {
                                    this.$refs.video.srcObject = stream;
                                    this.$refs.video.play();
                                });
                            } catch (error) {
                                this.cameraError = window.isSecureContext
                                    ? 'Camera permission was blocked or no camera was found.'
                                    : 'The camera needs a secure (https://) connection. Upload a photo instead.';
                            }
                        },
                        stopCamera() {
                            const stream = this.$refs.video?.srcObject;

                            if (stream) {
                                stream.getTracks().forEach((track) => track.stop());
                            }

                            if (this.$refs.video) {
                                this.$refs.video.srcObject = null;
                            }

                            this.cameraActive = false;
                        },
                        capturePhoto() {
                            const video = this.$refs.video;
                            const canvas = this.$refs.canvas;

                            canvas.width = video.videoWidth || 640;
                            canvas.height = video.videoHeight || 640;
                            canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);

                            canvas.toBlob((blob) => {
                                if (! blob) {
                                    this.cameraError = 'Could not capture a photo. Please try again.';

                                    return;
                                }

                                const file = new File([blob], 'camera-avatar.jpg', { type: 'image/jpeg' });
                                const transfer = new DataTransfer();
                                transfer.items.add(file);
                                this.$refs.avatarInput.files = transfer.files;
                                this.$refs.avatarInput.dispatchEvent(new Event('change', { bubbles: true }));
                                this.capturedPreview = URL.createObjectURL(blob);
                                this.stopCamera();
                            }, 'image/jpeg', 0.9);
                        },
                    }"
                    x-init="$watch('capturedPreview', (value, oldValue) => { if (oldValue) URL.revokeObjectURL(oldValue) })"
                    class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4"
                >
                    <div class="mx-auto grid h-28 w-28 place-items-center overflow-hidden rounded-lg bg-zinc-950 text-2xl font-semibold text-white">
                        <template x-if="capturedPreview">
                            <img :src="capturedPreview" alt="{{ $name }} captured profile photo preview" class="h-full w-full object-cover">
                        </template>

                        @if ($avatar)
                            <img x-show="! capturedPreview" src="{{ $avatar->temporaryUrl() }}" alt="{{ $name }} profile photo preview" class="h-full w-full object-cover">
                        @elseif ($user->avatarUrl())
                            <img x-show="! capturedPreview" src="{{ $user->avatarUrl() }}" alt="{{ $user->name }} profile photo" class="h-full w-full object-cover">
                        @else
                            <span x-show="! capturedPreview">{{ $user->initials() }}</span>
                        @endif
                    </div>

                    <flux:field class="mt-4">
                        <flux:label>{{ __('Profile photo') }}</flux:label>
                        <flux:input
                            type="file"
                            x-ref="avatarInput"
                            wire:model="avatar"
                            accept=".jpg,.jpeg,.png,.webp"
                            capture="user"
                            @change="if (! cameraActive) { if (capturedPreview) URL.revokeObjectURL(capturedPreview); capturedPreview = null }"
                        />
                        <flux:description>{{ __('Upload an image or take a camera photo. JPG, PNG, or WEBP up to 2 MB.') }}</flux:description>
                        <flux:error name="avatar" />
                    </flux:field>

                    <div class="mt-3 grid gap-2">
                        <div x-show="cameraActive" x-cloak class="overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-black">
                            <video x-ref="video" playsinline muted class="aspect-square w-full object-cover"></video>
                        </div>

                        <canvas x-ref="canvas" class="hidden"></canvas>

                        <p x-show="cameraError" x-text="cameraError" x-cloak class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-800"></p>

                        <div class="grid gap-2">
                            <flux:button x-show="! cameraActive" type="button" @click="startCamera" variant="outline" size="sm" icon="camera" class="w-full">
                                {{ __('Take photo') }}
                            </flux:button>

                            <div x-show="cameraActive" x-cloak class="grid grid-cols-2 gap-2">
                                <flux:button type="button" @click="capturePhoto" variant="primary" size="sm" icon="camera">
                                    {{ __('Capture') }}
                                </flux:button>

                                <flux:button type="button" @click="stopCamera" variant="outline" size="sm" icon="x-mark">
                                    {{ __('Cancel') }}
                                </flux:button>
                            </div>
                        </div>
                    </div>

                    @if ($user->avatar_path)
                        <flux:button type="button" wire:click="removeAvatar" wire:loading.attr="disabled" wire:target="removeAvatar" variant="outline" size="sm" icon="trash" class="mt-3 w-full">
                            {{ __('Remove photo') }}
                        </flux:button>
                    @endif
                </div>

                <div class="grid gap-5 md:grid-cols-2">
                <flux:field>
                    <flux:label>{{ __('Name') }}</flux:label>
                    <flux:input wire:model.blur="name" icon="user" required />
                    <flux:error name="name" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Email') }}</flux:label>
                    <flux:input type="email" value="{{ $user->email }}" icon="envelope" disabled />
                    <flux:description>{{ __('Email changes are managed from Users or Tenant owner settings.') }}</flux:description>
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Role') }}</flux:label>
                    <flux:input value="{{ str_replace('_', ' ', $user->role) }}" icon="shield-check" disabled />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Tenant') }}</flux:label>
                    <flux:input value="{{ $user->tenant?->company_name ?? 'Platform' }}" icon="building-storefront" disabled />
                </flux:field>
                </div>
            </div>
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div>
                <h2 class="text-base font-semibold">{{ __('Password') }}</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Leave these fields blank if you are only updating your name.') }}</p>
            </div>

            <div class="mt-5 grid gap-5 md:grid-cols-2">
                <flux:field class="md:col-span-2">
                    <flux:label>{{ __('Current password') }}</flux:label>
                    <flux:input type="password" wire:model.blur="current_password" icon="key" viewable />
                    <flux:error name="current_password" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('New password') }}</flux:label>
                    <flux:input type="password" wire:model.blur="password" icon="key" viewable />
                    <flux:description>{{ __('Use at least 8 characters.') }}</flux:description>
                    <flux:error name="password" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Confirm new password') }}</flux:label>
                    <flux:input type="password" wire:model.blur="password_confirmation" icon="key" viewable />
                    <flux:error name="password_confirmation" />
                </flux:field>
            </div>
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Language') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('The language the dashboard is shown in for you. Automatic follows your browser.') }}</p>
                </div>
                <flux:select class="md:w-64" wire:change="setLocale($event.target.value)">
                    <flux:select.option value="auto" :selected="$user->locale === null">{{ __('Automatic') }}</flux:select.option>
                    @foreach (\App\Support\Locales::SUPPORTED as $code => $languageName)
                        <flux:select.option value="{{ $code }}" :selected="$user->locale === $code">{{ $languageName }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-center">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Notifications') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Router alerts (offline, back online, high CPU/RAM) always show in the notification bell. Email is optional.') }}</p>
                </div>
                <flux:switch wire:click="toggleEmailNotifications" :checked="$user->notify_by_email" label="{{ __('Email me too') }}" />
            </div>
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Passkeys') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Use fingerprint, face unlock, Windows Hello, or a hardware security key for quicker passwordless sign-in.') }}</p>
                </div>

                <flux:badge :color="$passkeyCount > 0 ? 'emerald' : 'zinc'">
                    {{ $passkeyCount > 0 ? $passkeyCount.' registered' : 'Not configured' }}
                </flux:badge>
            </div>

            <div class="mt-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center">
                    <div>
                        <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ __('Trusted device sign-in') }}</p>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Passkeys are separate from authenticator 2FA. They make sign-in smoother, while 2FA policy still controls whether admins can open protected dashboard screens.') }}</p>
                        <p class="mt-2 text-xs leading-5 text-zinc-500 dark:text-zinc-400">{{ __('Adding a passkey needs a secure (https://) connection.') }}</p>
                    </div>

                    <flux:button href="{{ route('admin.passkeys.index') }}" wire:navigate variant="outline" icon="key">
                        {{ __('Manage passkeys') }}
                    </flux:button>
                </div>
            </div>
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Two-Factor Authentication') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Require a one-time code from an authenticator app when signing in.') }}</p>
                </div>

                <flux:badge :color="$user->hasTwoFactorEnabled() ? 'emerald' : 'zinc'">
                    {{ $user->hasTwoFactorEnabled() ? 'Enabled' : 'Not enabled' }}
                </flux:badge>
            </div>

            @if ($plainRecoveryCodes)
                <div
                    x-data="{ copied: false }"
                    class="mt-5 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                        <div>
                            <p class="font-medium">{{ __('Save these recovery codes now. They will not be shown again.') }}</p>
                            <p class="mt-1 text-amber-800">{{ __('Copy them into a password manager or keep them somewhere private.') }}</p>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <flux:button
                                type="button"
                                variant="outline"
                                size="sm"
                                icon="clipboard"
                                @click="copied = await window.copyText(@js(implode(PHP_EOL, $plainRecoveryCodes))); setTimeout(() => copied = false, 1800)"
                            >
                                <span x-show="! copied">{{ __('Copy recovery codes') }}</span>
                                <span x-cloak x-show="copied">{{ __('Copied') }}</span>
                            </flux:button>

                            <flux:button
                                type="button"
                                variant="outline"
                                size="sm"
                                icon="arrow-down-tray"
                                @click="window.downloadTextFile(@js('mms-radius-recovery-codes-'.str($user->email)->replace(['@', '.'], '-')->slug().'.txt'), @js('HotspotFreeRAD recovery codes for '.$user->email.PHP_EOL.PHP_EOL.implode(PHP_EOL, $plainRecoveryCodes).PHP_EOL))"
                            >
                                {{ __('Download') }}
                            </flux:button>
                        </div>
                    </div>

                    <div class="mt-3 grid gap-2 font-mono text-xs sm:grid-cols-2">
                        @foreach ($plainRecoveryCodes as $code)
                            <span class="rounded border border-amber-200 bg-white dark:bg-zinc-900 px-3 py-2">{{ $code }}</span>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($twoFactorSetupSecret && ! $user->hasTwoFactorEnabled())
                <div class="mt-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_260px]">
                        <div>
                            <p class="text-sm font-medium">{{ __('Add this account to your authenticator app') }}</p>
                            <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Scan the QR code with Google Authenticator, Authy, Microsoft Authenticator, or 1Password. Use the setup key if the app asks for manual entry.') }}</p>

                            <div class="mt-4 rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Scan QR code') }}</p>
                                <div class="mt-3 flex justify-center">
                                    <div class="[&_svg]:h-48 [&_svg]:w-48 rounded-md border border-zinc-100 dark:border-zinc-800 bg-white dark:bg-zinc-900 p-2">
                                        {!! $twoFactorQrCodeSvg !!}
                                    </div>
                                </div>
                            </div>

                            <div x-data="{ copied: false }" class="mt-4 rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                <div class="flex items-center justify-between gap-3">
                                    <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Setup key') }}</p>
                                    <button
                                        type="button"
                                        class="text-xs font-medium text-zinc-600 dark:text-zinc-400 underline decoration-zinc-300 underline-offset-4 hover:text-zinc-950 dark:hover:text-zinc-100"
                                        @click="copied = await window.copyText(@js($twoFactorSetupSecret)); setTimeout(() => copied = false, 1800)"
                                    >
                                        <span x-show="! copied">{{ __('Copy setup key') }}</span>
                                        <span x-cloak x-show="copied">{{ __('Copied') }}</span>
                                    </button>
                                </div>
                                <p class="mt-2 break-all font-mono text-sm text-zinc-900 dark:text-zinc-100">{{ $twoFactorSetupSecret }}</p>
                            </div>

                            <div x-data="{ copied: false }" class="mt-3 rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-3">
                                <div class="flex items-center justify-between gap-3">
                                    <p class="text-xs font-medium uppercase text-zinc-500 dark:text-zinc-400">{{ __('Authenticator URI') }}</p>
                                    <button
                                        type="button"
                                        class="text-xs font-medium text-zinc-600 dark:text-zinc-400 underline decoration-zinc-300 underline-offset-4 hover:text-zinc-950 dark:hover:text-zinc-100"
                                        @click="copied = await window.copyText(@js($twoFactorProvisioningUri)); setTimeout(() => copied = false, 1800)"
                                    >
                                        <span x-show="! copied">{{ __('Copy URI') }}</span>
                                        <span x-cloak x-show="copied">{{ __('Copied') }}</span>
                                    </button>
                                </div>
                                <p class="mt-2 break-all font-mono text-xs text-zinc-600 dark:text-zinc-400">{{ $twoFactorProvisioningUri }}</p>
                            </div>
                        </div>

                        <div class="rounded-md border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 p-4 text-sm text-zinc-600 dark:text-zinc-400">
                            <p class="font-medium text-zinc-900 dark:text-zinc-100">{{ __('Then verify') }}</p>
                            <p class="mt-2">{{ __('Enter the 6-digit code from the app to finish enabling 2FA.') }}</p>

                            <flux:field class="mt-4">
                                <flux:label>{{ __('Authentication code') }}</flux:label>
                                <flux:input wire:model.blur="two_factor_code" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" />
                                <flux:error name="two_factor_code" />
                            </flux:field>

                            <flux:button type="button" wire:click="confirmTwoFactor" wire:loading.attr="disabled" wire:target="confirmTwoFactor" variant="primary" icon="shield-check" class="mt-4 w-full">
                                {{ __('Confirm 2FA') }}
                            </flux:button>
                        </div>
                    </div>
                </div>
            @elseif ($user->hasTwoFactorEnabled())
                <div class="mt-5 grid gap-4 lg:grid-cols-2">
                    <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                        <p class="text-sm font-medium">{{ __('Recovery codes') }}</p>
                        <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Use one recovery code if you lose access to your authenticator app. Regenerating codes invalidates the old set.') }}</p>
                        <flux:button type="button" wire:click="regenerateRecoveryCodes" wire:loading.attr="disabled" wire:target="regenerateRecoveryCodes" variant="outline" icon="arrow-path" class="mt-4">
                            {{ __('Regenerate codes') }}
                        </flux:button>
                    </div>

                    <div class="rounded-lg border border-red-200 bg-red-50 p-4">
                        <p class="text-sm font-medium text-red-950">{{ __('Disable two-factor authentication') }}</p>
                        <p class="mt-2 text-sm leading-6 text-red-800">{{ __('Enter your current password to remove the extra login check from this account.') }}</p>
                        <flux:field class="mt-4">
                            <flux:label>{{ __('Current password') }}</flux:label>
                            <flux:input type="password" wire:model.blur="two_factor_disable_password" icon="key" viewable />
                            <flux:error name="two_factor_disable_password" />
                        </flux:field>
                        <flux:button type="button" wire:click="disableTwoFactor" wire:loading.attr="disabled" wire:target="disableTwoFactor" variant="danger" icon="shield-exclamation" class="mt-4">
                            {{ __('Disable 2FA') }}
                        </flux:button>
                    </div>
                </div>
            @else
                <div class="mt-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('Recommended for every super admin and tenant admin. Setup takes about one minute and protects the account even if a password is exposed.') }}</p>
                    <flux:button type="button" wire:click="startTwoFactorSetup" wire:loading.attr="disabled" wire:target="startTwoFactorSetup" variant="primary" icon="shield-check" class="mt-4">
                        {{ __('Enable 2FA') }}
                    </flux:button>
                </div>
            @endif
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Active Sessions') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Review browsers currently signed in to this admin account.') }}</p>
                </div>

                <flux:badge color="zinc">
                    {{ $sessionDriverSupported ? $activeSessions->count().' tracked' : 'Unavailable' }}
                </flux:badge>
            </div>

            @if (! $sessionDriverSupported)
                <div class="mt-5 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    {{ __('Active session management needs the database session driver. Set SESSION_DRIVER=database to enable it.') }}
                </div>
            @else
                <div class="mt-5 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <div class="divide-y divide-zinc-200 dark:divide-zinc-700 bg-white dark:bg-zinc-900">
                        @forelse ($activeSessions as $session)
                            <div class="flex flex-col justify-between gap-3 p-4 md:flex-row md:items-center">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="font-medium">{{ $session['device'] }}</p>
                                        @if ($session['is_current'])
                                            <flux:badge color="emerald" size="sm">{{ __('Current session') }}</flux:badge>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $session['ip_address'] }}</p>
                                    <p class="mt-1 truncate text-xs text-zinc-400 dark:text-zinc-500">{{ $session['user_agent'] ?: 'No user agent recorded' }}</p>
                                </div>

                                <div class="shrink-0 text-sm text-zinc-500 dark:text-zinc-400">
                                    {{ $session['last_active']->diffForHumans() }}
                                </div>
                            </div>
                        @empty
                            <div class="p-4 text-sm text-zinc-500 dark:text-zinc-400">
                                {{ __('No active sessions were found yet.') }}
                            </div>
                        @endforelse
                    </div>
                </div>

                <div class="mt-5 rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="text-sm font-medium">{{ __('Sign out other sessions') }}</p>
                    <p class="mt-2 text-sm leading-6 text-zinc-600 dark:text-zinc-400">{{ __('This keeps your current browser signed in and removes every other active session for this account.') }}</p>

                    <div class="mt-4 grid gap-3 md:grid-cols-[minmax(0,1fr)_auto] md:items-start">
                        <flux:field>
                            <flux:label>{{ __('Current password') }}</flux:label>
                            <flux:input type="password" wire:model.blur="logout_other_sessions_password" icon="key" viewable />
                            <flux:error name="logout_other_sessions_password" />
                        </flux:field>

                        <flux:button type="button" wire:click="logoutOtherSessions" wire:loading.attr="disabled" wire:target="logoutOtherSessions" variant="outline" icon="arrow-left-start-on-rectangle" class="md:mt-6">
                            {{ __('Sign out others') }}
                        </flux:button>
                    </div>
                </div>
            @endif
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Mobile App Devices') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Phones/tablets currently signed in to the :app companion app with this account. Revoke a device here if it\'s lost or no longer yours -- useful precisely because the device itself may not be in hand to sign itself out.', ['app' => config('app.name')]) }}</p>
                </div>

                <flux:badge color="zinc">
                    {{ $mobileDevices->count() }} tracked
                </flux:badge>
            </div>

            <div class="mt-5 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <div class="divide-y divide-zinc-200 dark:divide-zinc-700 bg-white dark:bg-zinc-900">
                    @forelse ($mobileDevices as $device)
                        <div class="flex flex-col justify-between gap-3 p-4 md:flex-row md:items-center">
                            <div class="min-w-0">
                                <p class="font-medium">{{ $device->name }}</p>
                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                                    Signed in {{ $device->created_at?->diffForHumans() }}
                                    {{ __('·') }}
                                    {{ $device->last_used_at ? 'Last active '.$device->last_used_at->diffForHumans() : 'Never used' }}
                                </p>
                            </div>

                            <flux:button size="sm" variant="danger" wire:click="revokeDevice({{ $device->id }})" wire:confirm="Revoke mobile app access for &quot;{{ $device->name }}&quot;? It will need to sign in again to use the app.">
                                {{ __('Revoke') }}
                            </flux:button>
                        </div>
                    @empty
                        <div class="p-4 text-sm text-zinc-500 dark:text-zinc-400">
                            {{ __('No mobile app devices have signed in yet.') }}
                        </div>
                    @endforelse
                </div>
            </div>
        </section>

        <section class="border-t border-zinc-200 dark:border-zinc-700 pt-6">
            <div class="flex flex-col justify-between gap-3 md:flex-row md:items-start">
                <div>
                    <h2 class="text-base font-semibold">{{ __('Security Activity') }}</h2>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Recent sign-in and profile security events for this account.') }}</p>
                </div>

                <flux:badge color="zinc">
                    {{ $securityActivities->count() }} recent
                </flux:badge>
            </div>

            <div class="mt-5 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900">
                <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($securityActivities as $activity)
                        <div class="flex flex-col justify-between gap-3 p-4 md:flex-row md:items-start">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-400">
                                        @if (str_contains($activity->action, 'two_factor'))
                                            <flux:icon.shield-check class="size-4" />
                                        @elseif (str_contains($activity->action, 'passkey'))
                                            <flux:icon.key class="size-4" />
                                        @elseif (str_contains($activity->action, 'login') || str_contains($activity->action, 'logout'))
                                            <flux:icon.arrow-left-start-on-rectangle class="size-4" />
                                        @else
                                            <flux:icon.key class="size-4" />
                                        @endif
                                    </span>
                                    <div class="min-w-0">
                                        <p class="font-medium">{{ $activity->label }}</p>
                                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $activity->ip_address ?: 'Unknown IP' }}</p>
                                    </div>
                                </div>

                                <p class="mt-2 truncate text-xs text-zinc-400 dark:text-zinc-500">{{ $activity->user_agent ?: 'No user agent recorded' }}</p>
                            </div>

                            <div class="shrink-0 text-sm text-zinc-500 dark:text-zinc-400">
                                {{ $activity->created_at->diffForHumans() }}
                            </div>
                        </div>
                    @empty
                        <div class="p-4 text-sm text-zinc-500 dark:text-zinc-400">
                            {{ __('No security activity has been recorded yet.') }}
                        </div>
                    @endforelse
                </div>
            </div>
        </section>
    </div>

    <div class="mt-6 flex flex-wrap gap-3">
        <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save,avatar">
            <span wire:loading.remove wire:target="save,avatar">{{ __('Save profile') }}</span>
            <span wire:loading wire:target="save,avatar">{{ __('Saving...') }}</span>
        </flux:button>
        <flux:button href="{{ route('admin.dashboard') }}" wire:navigate variant="outline" icon="arrow-left">{{ __('Back to dashboard') }}</flux:button>
    </div>
</form>
