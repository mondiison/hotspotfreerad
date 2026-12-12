<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\User;
use App\Support\BillingPlanLimits;
use App\Support\HotspotTemplateCatalog;
use Illuminate\Validation\Rule;

/**
 * "custom hotspot login screen, template builder... access to templates
 * should also be plan based" (2026-12-12) -- the save-side half of the
 * template gallery + config panel (HotspotTemplateCatalog is the read-side
 * catalog, PortalController::renderForMac() is where a customer's actual
 * portal page resolves a shop's choice back down to something safe to
 * render, since a tenant's plan can be downgraded after they picked a
 * premium template).
 */
class HotspotTemplateService
{
    public function rules(): array
    {
        return [
            'hotspot_template' => ['required', 'string', Rule::in(array_keys(HotspotTemplateCatalog::all()))],
            'hide_powered_by' => ['nullable', 'boolean'],
        ];
    }

    /**
     * $actor is who's saving (for the plan check -- super_admin always
     * passes, per BillingPlanLimits::planSupportsFeature()'s own existing
     * bypass), not necessarily the shop's own tenant_admin -- a
     * super_admin can edit any shop's template too.
     */
    public function update(Shop $shop, array $data, User $actor): Shop
    {
        $templateKey = $data['hotspot_template'];

        if (HotspotTemplateCatalog::isPremium($templateKey)) {
            BillingPlanLimits::assertCanEnableFeature($actor, 'premium_hotspot_templates', 'premium hotspot templates');
        }

        // Self-heal, the same way RouterNetworkSettingsCard force-blanks
        // POS's extra-ports field whenever its own prerequisite toggle is
        // off: a direct POST can't hide the footer ad on a non-premium
        // plan regardless of what's submitted, even if a stale form
        // somehow still shows the checkbox as checked.
        $hidePoweredBy = (bool) ($data['hide_powered_by'] ?? false);
        if ($hidePoweredBy && ! BillingPlanLimits::planSupportsFeature($actor, 'premium_hotspot_templates')) {
            $hidePoweredBy = false;
        }

        $shop->update([
            'hotspot_template' => $templateKey,
            'hide_powered_by' => $hidePoweredBy,
        ]);

        return $shop->refresh();
    }
}
