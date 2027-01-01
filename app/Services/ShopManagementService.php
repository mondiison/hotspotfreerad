<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\User;
use App\Support\BillingPlanLimits;
use App\Support\Locales;
use App\Support\TenantAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShopManagementService
{
    public function rules(): array
    {
        return [
            'tenant_id' => ['required', 'exists:tenants,id'],
            'name' => ['required', 'string', 'max:255'],
            'location_city' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:255'],
            'portal_locale' => ['nullable', Rule::in(array_keys(Locales::SUPPORTED))],
            'is_active' => ['nullable', 'boolean'],
            'online_payments_enabled' => ['nullable', 'boolean'],
            'allow_test_access' => ['nullable', 'boolean'],
            'auto_recover_mac_changes' => ['nullable', 'boolean'],
            'collect_customer_phone' => ['nullable', 'boolean'],
            'collect_customer_email' => ['nullable', 'boolean'],
            'require_customer_phone' => ['nullable', 'boolean'],
            'pppoe_expiry_reminders_enabled' => ['nullable', 'boolean'],
            'trial_enabled' => ['nullable', 'boolean'],
            'trial_duration_minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
            'trial_max_uses_per_day' => ['nullable', 'integer', 'min:1', 'max:255'],
            'trial_speed_limit_profile' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function validated(Request $request): array
    {
        return $this->normalize(
            $request->validate($this->rules()) + ['is_active' => false],
            $request->user()
        );
    }

    public function create(array $data, User $user): Shop
    {
        BillingPlanLimits::assertCanCreateShop($user);

        return Shop::create($this->normalize($data, $user));
    }

    public function update(Shop $shop, array $data, User $user): Shop
    {
        TenantAccess::assertShop($shop, $user);

        $shop->update($this->normalize($data, $user));

        return $shop;
    }

    public function delete(Shop $shop, User $user): void
    {
        TenantAccess::assertShop($shop, $user);

        $shop->delete();
    }

    public function normalize(array $data, User $user): array
    {
        if (! $user->isSuperAdmin()) {
            $data['tenant_id'] = $user->tenant_id;
        }

        $data['location_city'] = filled($data['location_city'] ?? null) ? $data['location_city'] : null;
        $data['contact_phone'] = filled($data['contact_phone'] ?? null) ? $data['contact_phone'] : null;
        // Only touched when sent, so callers that don't know this field (the app) leave it alone.
        if (array_key_exists('portal_locale', $data)) {
            $data['portal_locale'] = filled($data['portal_locale']) ? strtolower((string) $data['portal_locale']) : null;
        }
        $data['is_active'] = (bool) ($data['is_active'] ?? false);
        // Only touched when sent, like portal_locale, so the app (which never sends
        // it) can't switch a shop's online payments off by saving other fields.
        if (array_key_exists('online_payments_enabled', $data)) {
            $data['online_payments_enabled'] = (bool) $data['online_payments_enabled'];
        }
        $data['allow_test_access'] = (bool) ($data['allow_test_access'] ?? false);
        $data['auto_recover_mac_changes'] = (bool) ($data['auto_recover_mac_changes'] ?? false);
        $data['collect_customer_phone'] = (bool) ($data['collect_customer_phone'] ?? false);
        $data['collect_customer_email'] = (bool) ($data['collect_customer_email'] ?? false);
        // Requiring a field that isn't even shown makes no sense -- self-heal the
        // same way RouterNetworkSettingsCard force-blanks POS's extra-ports field
        // whenever its own prerequisite toggle is off, rather than trust a disabled
        // checkbox's submitted value.
        $data['require_customer_phone'] = $data['collect_customer_phone'] && (bool) ($data['require_customer_phone'] ?? false);
        $data['pppoe_expiry_reminders_enabled'] = (bool) ($data['pppoe_expiry_reminders_enabled'] ?? false);
        $data['trial_enabled'] = (bool) ($data['trial_enabled'] ?? false);
        $data['trial_duration_minutes'] = (int) ($data['trial_duration_minutes'] ?? 15);
        $data['trial_max_uses_per_day'] = (int) ($data['trial_max_uses_per_day'] ?? 1);
        $data['trial_speed_limit_profile'] = filled($data['trial_speed_limit_profile'] ?? null) ? $data['trial_speed_limit_profile'] : '1M/1M';

        return $data;
    }
}
