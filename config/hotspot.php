<?php

return [
    'security_activity_retention_days' => (int) env('SECURITY_ACTIVITY_RETENTION_DAYS', 180),
    'router_metrics_retention_days' => (int) env('ROUTER_METRICS_RETENTION_DAYS', 90),
    // How long a deleted router stays restorable before it is removed for good.
    'router_archive_retention_days' => (int) env('ROUTER_ARCHIVE_RETENTION_DAYS', 30),

    // 2026-10-17: on by default (unlike WIREGUARD_MANAGE_PEERS/AUTO_PROVISION_ROUTERS/
    // ZEROTIER_MANAGE_MEMBERS, which gate live-infrastructure-mutating scheduled
    // commands and stay off until deliberately enabled on the Pi) -- capturing a
    // device's DHCP hostname is read-only and meant to just work in production with
    // no setup. Explicitly off in phpunit.xml's testing environment instead: every
    // Router row created in a test auto-generates real-looking API credentials
    // (Router::booted()), so CaptureSubscriptionDeviceHostname::handle() would
    // otherwise attempt a genuine (and genuinely slow, ~5s-per-candidate-host)
    // RouterOS connection against a fake test IP on every one of the many existing
    // tests that call RadiusProvisioningService::grantSubscriptionAccess() --
    // none of which have anything to do with this feature. Tests for the feature
    // itself call the job's handle() directly (mirroring SyncRouterWalledGardenTest)
    // or flip this config on for the one assertion that needs it.
    'capture_device_hostname' => (bool) env('CAPTURE_DEVICE_HOSTNAME', true),

    // After a POS/Staff/Mgmt device is registered or renewed, tell its shop's
    // routers to re-check its MAC (RetryMacAuthOnShopRouters). Off in tests
    // for the same reason as capture_device_hostname above.
    'retry_mac_auth' => (bool) env('RETRY_MAC_AUTH', true),

    // Early-warning health checks (hotspot:health-check, every minute).
    // Super admins are alerted when a problem starts, reminded while it
    // lasts, and told when it clears. Service names are systemd units; set
    // one to an empty string to skip that check (e.g. on a dev machine).
    'health' => [
        'freeradius_service' => env('HEALTH_FREERADIUS_SERVICE', 'freeradius'),
        'queue_worker_service' => env('HEALTH_QUEUE_WORKER_SERVICE', 'hotspotfreerad-worker'),
        // A shop is flagged when, among customers granted access in the
        // last window, at least `login_failure_min_grants` were granted and
        // `login_failure_ratio` or more never started a RADIUS session.
        'login_failure_window_minutes' => (int) env('HEALTH_LOGIN_FAILURE_WINDOW', 30),
        'login_grace_minutes' => (int) env('HEALTH_LOGIN_GRACE', 5),
        'login_failure_min_grants' => (int) env('HEALTH_LOGIN_FAILURE_MIN_GRANTS', 3),
        'login_failure_ratio' => (float) env('HEALTH_LOGIN_FAILURE_RATIO', 0.6),
        'reminder_minutes' => (int) env('HEALTH_REMINDER_MINUTES', 60),
    ],
];
