<?php

namespace App\Http\Resources\Api;

use App\Models\SupportedRouterModel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Deliberately excludes every technical/secret field (wireguard keys,
 * api_username/api_password, shared_secret, zerotier_ip) -- this backs the
 * tenant_admin-facing router picker for the remote console (see
 * RouterConsoleController), and Phase 1's router-detail lockdown means
 * tenant_admin must never see those values anywhere, including here.
 *
 * last_seen_at/detected_status are neither technical nor secret -- plain
 * monitoring info, already shown to tenant_admin on the web dashboard
 * (Router::detected_status) -- so both are safe to add here for every
 * caller of this shared resource. Both are only ever populated when the
 * calling controller has run them through
 * RadiusAccountingStats::refreshRouterHealth() first; a caller that
 * hasn't just gets null/is_online's own stale DB value, same as before.
 */
class RouterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'shop_name' => $this->whenLoaded('shop', fn () => $this->shop?->name),
            'tunnel_mode' => $this->tunnel_mode,
            'is_online' => (bool) $this->is_online,
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            'detected_status' => $this->detected_status,
            // Direct live report: the mobile "Change Wi-Fi name" card was
            // shown unconditionally, even for a router with no built-in
            // Wi-Fi radio at all -- matching the web admin/Client pages'
            // own existing enable_builtin_wifi gate so the app can hide/
            // disable that card the same way.
            'has_builtin_wifi' => (bool) ($this->provisioning_settings['enable_builtin_wifi'] ?? false),
            // Same reasoning, for the mobile "Change management Wi-Fi" card
            // (2026-12-11) -- needs both flags, mirroring
            // RouterConsoleController::mgmtWifiEnabled()'s own check.
            'has_mgmt_wifi' => (bool) ($this->provisioning_settings['enable_builtin_wifi'] ?? false)
                && (bool) ($this->provisioning_settings['enable_mgmt_wifi'] ?? false),
            // 2026-12-11, direct report ("the text field should display the
            // current name of the wireless interface, currently is blank"):
            // the SSID-change forms had nothing to prefill from at all --
            // these are the router's own saved values (same provisioning_
            // settings keys the web wizard/MikroTikProvisioningService
            // already read), not a live RouterOS call, so this is free.
            'hotspot_ssid' => $this->provisioning_settings['hotspot_ssid'] ?? null,
            'mgmt_wifi_ssid' => $this->provisioning_settings['mgmt_wifi_ssid'] ?? null,
            // POS Wi-Fi name/password editing in the app (2026-12-31).
            'has_pos_wifi' => (bool) ($this->provisioning_settings['enable_builtin_wifi'] ?? false)
                && (bool) ($this->provisioning_settings['enable_pos'] ?? false),
            'pos_ssid' => ($this->provisioning_settings['enable_pos'] ?? false)
                ? ($this->provisioning_settings['pos_ssid'] ?? 'MMS POS')
                : null,
            // The router's own detected model (see RouterInsight/
            // RoutersIndex::detectHardware() on web, which already persist
            // this opportunistically) -- shown on the new Overview tab.
            'detected_board_name' => $this->detected_board_name,
            // Phase 2 (2026-12-18): a photo from the super-admin router
            // catalog, matched on the detected board name.
            'model_image_url' => SupportedRouterModel::matchBoardName($this->detected_board_name)?->imageUrl(),
            'prevent_tethering' => (bool) ($this->provisioning_settings['prevent_tethering'] ?? false),
        ];
    }
}
