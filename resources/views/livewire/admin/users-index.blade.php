<div>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="space-y-2">
            @if ($savedMessage)
                <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ $savedMessage }}
                </div>
            @endif

            @error('user')
                <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    {{ $message }}
                </div>
            @enderror
        </div>

        <flux:button type="button" variant="primary" icon="plus" wire:click="create" wire:loading.attr="disabled" wire:target="create,save">
            {{ __('Add User') }}
        </flux:button>
    </div>

    @php
        $roleLabels = ['super_admin' => 'Super admin', 'tenant_admin' => 'Tenant admin', 'tenant_staff' => 'Operator'];
        $usersActiveFilters = [];
        if (filled($search)) {
            $usersActiveFilters[] = ['label' => 'Search: "'.$search.'"', 'clear' => "\$set('search', '')"];
        }
        if (filled($role)) {
            $usersActiveFilters[] = ['label' => 'Role: '.($roleLabels[$role] ?? $role), 'clear' => "\$set('role', '')"];
        }
        if (filled($status)) {
            $usersActiveFilters[] = ['label' => 'Status: '.ucfirst($status), 'clear' => "\$set('status', '')"];
        }
        if (filled($passkey_status)) {
            $usersActiveFilters[] = ['label' => 'Passkey: '.($passkey_status === 'registered' ? 'Has passkey' : 'No passkey'), 'clear' => "\$set('passkey_status', '')"];
        }
    @endphp

    <x-admin.filter-bar modal-name="filters-users" :active="$usersActiveFilters">
        <div class="sm:col-span-2">
            <flux:input wire:model.live.debounce.350ms="search" icon="magnifying-glass" placeholder="{{ __('Search name, email, or tenant') }}" />
        </div>
        <flux:select wire:model.live="role">
            <flux:select.option value="">{{ __('All roles') }}</flux:select.option>
            <flux:select.option value="super_admin">{{ __('Super admin') }}</flux:select.option>
            <flux:select.option value="tenant_admin">{{ __('Tenant admin') }}</flux:select.option>
            <flux:select.option value="tenant_staff">{{ __('Operator (shop staff)') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="status">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            <flux:select.option value="active">{{ __('Active') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Inactive') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="passkey_status">
            <flux:select.option value="">{{ __('All passkeys') }}</flux:select.option>
            <flux:select.option value="registered">{{ __('Has passkey') }}</flux:select.option>
            <flux:select.option value="missing">{{ __('No passkey') }}</flux:select.option>
        </flux:select>
        <flux:button type="button" variant="outline" icon="x-mark" class="w-full sm:col-span-2" wire:click="clearFilters" x-on:click="$flux.modal('filters-users').close()" wire:loading.attr="disabled" wire:target="clearFilters,search,role,status,passkey_status">
            {{ __('Reset') }}
        </flux:button>
    </x-admin.filter-bar>

    <div class="overflow-x-auto overflow-y-hidden rounded-lg border border-zinc-200 dark:border-zinc-700 bg-white dark:bg-zinc-900 shadow-sm">
        <table class="min-w-[820px] w-full text-left text-sm">
            <thead class="border-b border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400">
                <tr>
                    <x-admin.sortable-th column="name" :sort-by="$sortBy" :sort-direction="$sortDirection">{{ __('User') }}</x-admin.sortable-th>
                    <th class="px-4 py-3 font-medium">{{ __('Tenant') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Role') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Security') }}</th>
                    <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-right font-medium">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($users as $managedUser)
                    <tr wire:key="user-{{ $managedUser->id }}">
                        <td class="px-4 py-3">
                            <p class="font-medium">{{ $managedUser->name }}</p>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $managedUser->email }}</p>
                        </td>
                        <td class="px-4 py-3 text-zinc-600 dark:text-zinc-400">{{ $managedUser->tenant?->company_name ?? 'Platform' }}</td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$managedUser->isSuperAdmin() ? 'purple' : ($managedUser->isTenantStaff() ? 'amber' : 'sky')">
                                {{ $managedUser->isTenantStaff() ? 'Operator' : str($managedUser->role)->replace('_', ' ')->title() }}
                            </flux:badge>
                            @if ($managedUser->isTenantStaff())
                                @if ($managedUser->shop)
                                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">Shop: {{ $managedUser->shop->name }}</p>
                                @else
                                    <p class="mt-1 text-xs font-medium text-amber-700 dark:text-amber-400">{{ __('No shop assigned — edit to assign one') }}</p>
                                @endif
                            @endif
                            @if ($managedUser->isTenantStaff() && ! empty($managedUser->permissions))
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ collect($managedUser->permissions)->map(fn ($key) => $permissionOptions[$key] ?? $key)->implode(', ') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-2">
                                <flux:badge :color="$managedUser->hasTwoFactorEnabled() ? 'emerald' : 'zinc'">
                                    {{ $managedUser->hasTwoFactorEnabled() ? '2FA on' : '2FA off' }}
                                </flux:badge>
                                <flux:badge :color="$managedUser->passkeys_count > 0 ? 'emerald' : 'zinc'">
                                    {{ $managedUser->passkeys_count > 0 ? $managedUser->passkeys_count.' '.str('passkey')->plural($managedUser->passkeys_count) : 'No passkey' }}
                                </flux:badge>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <flux:badge :color="$managedUser->is_active ? 'green' : 'zinc'">{{ $managedUser->is_active ? 'Active' : 'Inactive' }}</flux:badge>
                            @if ($managedUser->must_change_password)
                                <p class="mt-2 text-xs text-amber-700">{{ __('Password change required') }}</p>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap justify-end gap-2">
                                <flux:button type="button" variant="outline" size="sm" icon="pencil-square" wire:click="edit({{ $managedUser->id }})" wire:loading.attr="disabled" wire:target="edit({{ $managedUser->id }})">{{ __('Edit') }}</flux:button>
                                <flux:dropdown>
                                    <flux:button type="button" variant="outline" size="sm" icon="ellipsis-vertical" aria-label="{{ __('More actions') }}" />
                                    <flux:menu>
                                        <flux:menu.item wire:click="sendPasswordResetLink({{ $managedUser->id }})" icon="envelope">{{ __('Reset link') }}</flux:menu.item>
                                        @if (! auth()->user()->is($managedUser))
                                            <flux:menu.separator />
                                            <flux:menu.item wire:click="confirmDelete({{ $managedUser->id }})" icon="trash" variant="danger">{{ __('Delete') }}</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center">
                            <p class="font-medium">{{ __('No users match this view.') }}</p>
                            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Create admin accounts for platform operators or tenant workspace managers.') }}</p>
                            <flux:button type="button" variant="primary" icon="plus" class="mt-4" wire:click="create">{{ __('Add User') }}</flux:button>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $users->links() }}</div>

    <flux:modal wire:model.self="showFormModal" class="md:w-3xl" :dismissible="true" variant="flyout">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ $editingUserId ? 'Edit User' : 'Add User' }}</flux:heading>
                <flux:text class="mt-2">{{ __('Create controlled admin access without sharing tenant owner passwords.') }}</flux:text>
            </div>

            <form wire:submit.prevent="save" class="space-y-5">
                <div class="grid gap-5 md:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Name') }}</flux:label>
                        <flux:input wire:model.blur="name" icon="user" required />
                        <flux:error name="name" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Email') }}</flux:label>
                        <flux:input type="email" wire:model.blur="email" icon="envelope" required />
                        <flux:error name="email" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Tenant') }}</flux:label>
                        <flux:select wire:model.live="tenant_id" :disabled="! auth()->user()->isSuperAdmin()">
                            @if (auth()->user()->isSuperAdmin())
                                <flux:select.option value="">{{ __('Platform account') }}</flux:select.option>
                            @endif
                            @foreach ($tenants as $tenant)
                                <flux:select.option value="{{ $tenant->id }}">{{ $tenant->company_name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>{{ __('Tenant admins are scoped to one tenant. Super admins use Platform account.') }}</flux:description>
                        <flux:error name="tenant_id" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Role') }}</flux:label>
                        <flux:select wire:model.live="user_role" required>
                            @if (auth()->user()->isSuperAdmin())
                                <flux:select.option value="super_admin">{{ __('Super admin') }}</flux:select.option>
                            @endif
                            <flux:select.option value="tenant_admin">{{ __('Tenant admin') }}</flux:select.option>
                            <flux:select.option value="tenant_staff">{{ __('Operator (shop staff)') }}</flux:select.option>
                        </flux:select>
                        <flux:description>{{ __('Tenant admins manage the whole workspace. Staff are limited to the areas checked below.') }}</flux:description>
                        <flux:error name="role" />
                    </flux:field>

                    <flux:field class="md:col-span-2">
                        <flux:label>{{ $editingUserId ? 'New password' : 'Password' }}</flux:label>
                        <flux:input type="password" wire:model.blur="password" icon="key" viewable :required="! $editingUserId" />
                        <flux:description>{{ $editingUserId ? 'Leave blank to keep the current password.' : 'Use at least 8 characters, or create tenants from Tenant Management to email temporary passwords.' }}</flux:description>
                        <flux:error name="password" />
                    </flux:field>

                    <div class="md:col-span-2">
                        <flux:checkbox wire:model.live="is_active" label="{{ __('Active account') }}" :disabled="$editingUserId && auth()->id() === $editingUserId" />
                    </div>
                </div>

                @if ($user_role === 'tenant_staff')
                    <flux:checkbox.group wire:model.live="user_permissions" label="{{ __('Staff access') }}">
                        <flux:description>{{ __('Staff can only reach the areas checked here — everything else (billing, tenant/shop setup, user management) stays admin-only.') }}</flux:description>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($permissionOptions as $key => $label)
                                <flux:checkbox value="{{ $key }}" label="{{ $label }}" />
                            @endforeach
                        </div>
                    </flux:checkbox.group>
                    <flux:error name="permissions" />

                    <flux:field>
                        <flux:label>{{ __('Assigned shop') }}</flux:label>
                        <flux:select wire:model.live="user_shop_id">
                            <flux:select.option value="">{{ __('Choose a shop') }}</flux:select.option>
                            @foreach ($shopOptions as $shop)
                                <flux:select.option value="{{ $shop->id }}">{{ $shop->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:description>{{ __('Required. An operator runs one shop and only sees that shop\'s data, on the web admin and the mobile app alike.') }}</flux:description>
                        <flux:error name="shop_id" />
                    </flux:field>
                @endif

                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <h2 class="text-sm font-semibold text-zinc-950 dark:text-zinc-100">{{ __('Access guide') }}</h2>
                    <p class="mt-1 text-sm leading-6 text-zinc-600 dark:text-zinc-400">
                        {{ __('Use Super admin for platform billing, tenant creation, and global reporting. Use Tenant admin for a business owner who should see everything in that tenant\'s workspace. Use Staff for cashiers, support, or network staff who should only reach specific areas.') }}
                    </p>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:button type="button" variant="ghost" wire:click="$set('showFormModal', false)">{{ __('Cancel') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save User') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
                    </flux:button>
                </div>
            </form>
        </div>
    </flux:modal>

    <flux:modal wire:model.self="showDeleteModal" class="md:w-lg" :dismissible="false">
        <div class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('Delete User') }}</flux:heading>
                <flux:text class="mt-2">{{ __('This removes the admin sign-in account. Existing business records remain intact.') }}</flux:text>
            </div>

            @if ($deletingUser)
                <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800 p-4">
                    <p class="font-medium">{{ $deletingUser->name }}</p>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ $deletingUser->email }}</p>
                </div>
            @endif

            <div class="flex justify-end gap-3">
                <flux:button type="button" variant="ghost" wire:click="$set('showDeleteModal', false)">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" variant="danger" icon="trash" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">
                    <span wire:loading.remove wire:target="delete">{{ __('Delete User') }}</span>
                    <span wire:loading wire:target="delete">{{ __('Deleting...') }}</span>
                </flux:button>
            </div>
        </div>
    </flux:modal>
</div>
