<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\Tenant;
use App\Models\User;
use App\Support\StaffPermissions;
use App\Support\TenantAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserManagementService
{
    public function rules(User $actor, ?User $managedUser = null): array
    {
        $roles = $actor->isSuperAdmin() ? ['super_admin', 'tenant_admin', 'tenant_staff'] : ['tenant_admin', 'tenant_staff'];

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($managedUser)],
            'tenant_id' => [$actor->isSuperAdmin() ? 'nullable' : 'required', Rule::exists('tenants', 'id')],
            'role' => ['required', Rule::in($roles)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => [Rule::in(StaffPermissions::keys())],
            'shop_id' => ['nullable', 'required_if:role,tenant_staff', TenantAccess::shopExistsRule($actor)],
            'is_active' => ['nullable', 'boolean'],
            'password' => [$managedUser ? 'nullable' : 'required', 'string', 'min:8'],
        ];
    }

    public function validated(Request $request, ?User $managedUser = null): array
    {
        if (! $request->user()->isSuperAdmin()) {
            $request->merge(['tenant_id' => $request->user()->tenant_id]);
        }

        return $this->normalize(
            $request->validate($this->rules($request->user(), $managedUser)) + ['is_active' => false],
            $request->user(),
            $managedUser
        );
    }

    public function create(array $data, User $actor): User
    {
        return User::create($this->normalize($data, $actor));
    }

    public function update(User $managedUser, array $data, User $actor): User
    {
        $this->assertCanManage($actor, $managedUser);

        $managedUser->update($this->normalize($data, $actor, $managedUser));

        return $managedUser;
    }

    public function delete(User $managedUser, User $actor): void
    {
        $this->assertCanManage($actor, $managedUser);

        if ($actor->is($managedUser)) {
            throw ValidationException::withMessages([
                'user' => 'You cannot delete your own account while signed in.',
            ]);
        }

        $managedUser->delete();
    }

    public function tenantOptions(User $user): Collection
    {
        return $user->isSuperAdmin()
            ? Tenant::orderBy('company_name')->get()
            : Tenant::whereKey($user->tenant_id)->get();
    }

    /**
     * 2026-12-06: shops a staff member could be assigned to -- scoped to
     * whichever tenant the form currently has selected (not the acting
     * admin's own tenant, since a super admin manages staff across every
     * tenant), matching tenantOptions()'s own shape.
     */
    public function shopOptions(?int $tenantId): Collection
    {
        return $tenantId
            ? Shop::where('tenant_id', $tenantId)->orderBy('name')->get()
            : collect();
    }

    public function assertCanManage(User $actor, User $managedUser): void
    {
        abort_unless($actor->isSuperAdmin() || $managedUser->tenant_id === $actor->tenant_id, 403);
    }

    public function normalize(array $data, User $actor, ?User $managedUser = null): array
    {
        if (! $actor->isSuperAdmin()) {
            $data['tenant_id'] = $actor->tenant_id;
        }

        if (($data['role'] ?? null) === 'super_admin') {
            $data['tenant_id'] = null;
        }

        $data['permissions'] = ($data['role'] ?? null) === 'tenant_staff'
            ? array_values(array_intersect($data['permissions'] ?? [], StaffPermissions::keys()))
            : null;

        // 2026-12-06: shop_id only ever means something for a staff member
        // restricted to one shop -- a tenant_admin/super_admin must always
        // stay unrestricted regardless of what was submitted.
        $data['shop_id'] = ($data['role'] ?? null) === 'tenant_staff'
            ? ($data['shop_id'] ?? null)
            : null;

        // A super admin picks the tenant (2026-12-28): a tenant admin or staff
        // member needs one, and a staff member's shop must belong to it.
        if (in_array($data['role'] ?? null, ['tenant_admin', 'tenant_staff'], true) && blank($data['tenant_id'] ?? null)) {
            throw ValidationException::withMessages(['tenant_id' => 'Choose which tenant this user belongs to.']);
        }

        if (filled($data['shop_id']) && ! Shop::whereKey($data['shop_id'])->where('tenant_id', $data['tenant_id'])->exists()) {
            throw ValidationException::withMessages(['shop_id' => 'That shop belongs to a different tenant.']);
        }

        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        $data['is_active'] = (bool) ($data['is_active'] ?? false);

        if ($managedUser && $actor->is($managedUser)) {
            $data['is_active'] = true;
        }

        return $data;
    }
}
