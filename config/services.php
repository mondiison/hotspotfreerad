<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'firebase' => [
        // Absolute path to a Firebase service-account JSON key file -- blank
        // (the default) makes FcmPushService a logged no-op everywhere,
        // same "inert until deliberately enabled" pattern this app already
        // uses for WireGuard/ZeroTier management flags.
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'radius' => [
        'server_ip' => env('RADIUS_SERVER_IP', '10.8.0.1'),
        'auth_port' => (int) env('RADIUS_AUTH_PORT', 1812),
        'acct_port' => (int) env('RADIUS_ACCT_PORT', 1813),
        'manage_clients' => (bool) env('RADIUS_MANAGE_CLIENTS', false),
        'clients_file' => env('RADIUS_CLIENTS_FILE', '/etc/freeradius/3.0/clients.d/hotspotfreerad.conf'),
        'reload_command' => explode(' ', env('RADIUS_RELOAD_COMMAND', 'sudo -n systemctl reload-or-restart freeradius')),
        // 2026-12-11, direct request after a live outage: "hoping adding
        // or deleting router would not break it again" -- FreeRADIUS's
        // SQL-dynamic client loading (read_clients=yes) only reads the
        // `nas` table once, at its own startup, so a router added/removed
        // there has no effect on an already-running process until it's
        // restarted. Deliberately a real `restart`, not `reload`/
        // `reload-or-restart` above (that command exists for a different
        // purpose -- picking up the now-disabled static clients file --
        // and a plain reload does NOT re-run generate_sql_clients in
        // classic FreeRADIUS 3.x, confirmed live during the same outage).
        // Off by default -- opt in only on a VPS that actually has this
        // systemd service and a matching sudoers NOPASSWD rule.
        'auto_restart' => (bool) env('RADIUS_AUTO_RESTART', false),
        'auto_restart_command' => explode(' ', env('RADIUS_AUTO_RESTART_COMMAND', 'sudo -n systemctl restart freeradius')),
    ],

    'wireguard' => [
        'endpoint_host' => env('WIREGUARD_ENDPOINT_HOST', 'YOUR_PI_PUBLIC_IP'),
        'endpoint_port' => (int) env('WIREGUARD_ENDPOINT_PORT', 13231),
        'local_endpoint_host' => env('WIREGUARD_LOCAL_ENDPOINT_HOST'),
        'public_key' => env('WIREGUARD_PUBLIC_KEY', 'YOUR_PI_WG_PUBLIC_KEY'),
        'interface' => env('WIREGUARD_INTERFACE', 'wg-saas'),
        'manage_peers' => (bool) env('WIREGUARD_MANAGE_PEERS', false),
        // Takes no CLI arguments (reads "public-key\nallowed-ip\n" from stdin) so the
        // sudoers NOPASSWD rule for it needs no wildcards -- see docs/wireguard-server-setup.md.
        'set_peer_script' => env('WIREGUARD_SET_PEER_SCRIPT', '/usr/local/sbin/hotspotfreerad-wg-set-peer'),
        // Separate on/off switch from manage_peers -- this one touches the Pi's kernel
        // routing table (adding/removing "ip route ... proto hotspotfreerad" entries for
        // routers with provisioning_settings.route_lan_through_tunnel enabled), a
        // meaningfully different risk class from just updating WireGuard peer state, so
        // it gets its own explicit opt-in even though the proto tag makes removal safe.
        'manage_routes' => (bool) env('WIREGUARD_MANAGE_ROUTES', false),
        // Same stdin-driven, no-CLI-args shape as set_peer_script, for the same sudoers reason.
        'set_route_script' => env('WIREGUARD_SET_ROUTE_SCRIPT', '/usr/local/sbin/hotspotfreerad-wg-set-route'),
        // Direct live report (2026-12): a phone off the tunnel can't reach a router's
        // internal IP at all. The VPS that terminates this WireGuard tunnel also has a
        // real public IP -- reusing endpoint_host above, not a second config value --
        // so it can DNAT-forward a per-router port (Router::remote_ssh_port) straight
        // to that router's own :22. SSH only, deliberately: Winbox/WebFig both carry
        // more historical RouterOS CVE exposure, and SSH is routinely run on
        // non-standard ports in real deployments as accepted practice. See
        // RemoteSshForwardService's own docblock and docs/remote-ssh-forwarding-setup.md.
        // Deliberately gates only whether the mobile app SHOWS a public SSH
        // address, not whether anything auto-applies one -- the actual
        // firewall edit is a manual, admin-reviewed step per router (ufw,
        // not bare iptables, on this VPS -- see RemoteSshForwardService's
        // own docblock and docs/remote-ssh-forwarding-setup.md). Set this
        // true only once that manual setup has actually been done.
        'manage_ssh_forwards' => (bool) env('WIREGUARD_MANAGE_SSH_FORWARDS', false),
        // Custom protocol name every route this app manages is tagged with (registered
        // once in /etc/iproute2/rt_protos -- see docs/wireguard-server-setup.md), so
        // reconciliation can safely add/remove routes without ever touching anything
        // else in the Pi's routing table.
        'route_proto' => env('WIREGUARD_ROUTE_PROTO', 'hotspotfreerad'),
    ],

    'mikrotik' => [
        // Confirmed live 2026-09-22: ".local" is reserved for mDNS/Bonjour on iOS,
        // macOS, and many Android resolvers -- those devices never send a normal
        // unicast DNS query for a ".local" name to the router at all (only local
        // multicast discovery, which nothing here answers), so MikroTik's own hotspot
        // DNS interception -- which relies on intercepting a normal DNS query -- never
        // even sees the request. The device can never resolve this name, the
        // link-login-only GET never reaches the router, and the device stays stuck
        // unauthenticated forever: exactly the "Opening internet access" <-> "Access
        // provisioned" loop this was traced to. Any real subdomain works instead,
        // since this only ever needs to resolve via MikroTik's own local interception
        // for still-unauthenticated hotspot clients, never a real public DNS record.
        'hotspot_dns_name' => env('HOTSPOT_DNS_NAME', 'hotspot.example.com'),
        'portal_url' => env('HOTSPOT_PORTAL_URL'),
        // Off by default like every other automation flag in this app -- once on, a scheduled
        // job (hotspot:auto-provision-routers) retries provisionHotspot()/provisionPppoe() for
        // any router that has API credentials but hasn't completed provisioning yet, so pasting
        // just the bootstrap script is enough; the rest lands automatically once reachable.
        'auto_provision_routers' => (bool) env('AUTO_PROVISION_ROUTERS', false),
    ],

    'zerotier' => [
        // Self-hosted controller's local API -- reachable only from the Pi itself (loopback),
        // since the app and the controller run on the same machine. Not ZeroTier Central --
        // see docs/zerotier-fallback-setup.md for why (free-tier Central has no API access at all).
        'controller_url' => env('ZEROTIER_CONTROLLER_URL', 'http://127.0.0.1:9993'),
        // Path to the local zerotier-one service's own auth token file -- read at call time,
        // never stored as a secret in .env (the file is managed/rotated by zerotier-one itself).
        'auth_token_path' => env('ZEROTIER_AUTH_TOKEN_PATH', '/var/lib/zerotier-one/authtoken.secret'),
        // 16-hex-char self-hosted network ID (Pi's own ZT node ID + a chosen 6-char suffix),
        // created once during Pi bootstrap -- see docs/zerotier-fallback-setup.md.
        'network_id' => env('ZEROTIER_NETWORK_ID', 'YOUR_ZEROTIER_NETWORK_ID'),
        // The Pi's own fixed address on the ZeroTier network -- routers dial this (not
        // 10.8.0.1, which is the WireGuard-side address) for RADIUS traffic over the
        // ZeroTier fallback path. Recorded by hand once during Pi bootstrap, since
        // ZeroTier (not this app) assigns it -- see docs/zerotier-fallback-setup.md.
        'pi_ip' => env('ZEROTIER_PI_IP', 'YOUR_PI_ZEROTIER_IP'),
        // The /24 this app suggests for router addresses and pushes as each authorized
        // router's fixed IP assignment. Kept out of WireGuard's 10.8.0.x range so the two
        // are never confusable.
        'ip_prefix' => env('ZEROTIER_IP_PREFIX', '10.9.0'),
        // Guarded the same way WIREGUARD_MANAGE_PEERS is -- false everywhere by default.
        'manage_members' => (bool) env('ZEROTIER_MANAGE_MEMBERS', false),
    ],

    'flutterwave' => [
        'auth_url' => env('FLUTTERWAVE_AUTH_URL', 'https://idp.flutterwave.com/realms/flutterwave/protocol/openid-connect/token'),
        'base_url' => env('FLUTTERWAVE_BASE_URL', 'https://developersandbox-api.flutterwave.com'),
        'standard_base_url' => env('FLUTTERWAVE_STANDARD_BASE_URL', 'https://api.flutterwave.com/v3'),
        'client_id' => env('FLUTTERWAVE_CLIENT_ID'),
        'client_secret' => env('FLUTTERWAVE_CLIENT_SECRET'),
        'secret_key' => env('FLUTTERWAVE_SECRET_KEY'),
        'default_payment_method' => env('FLUTTERWAVE_DEFAULT_PAYMENT_METHOD', 'opay'),
        'webhook_secret_hash' => env('FLUTTERWAVE_WEBHOOK_SECRET_HASH'),
    ],

    'paystack' => [
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    ],

    'monnify' => [
        // Test/sandbox default -- per-shop "Environment" setting in Payment Setup
        // picks between this and live_base_url; env vars here only change the
        // defaults for shops that haven't explicitly saved an environment yet.
        'base_url' => env('MONNIFY_BASE_URL', 'https://sandbox.monnify.com'),
        'live_base_url' => env('MONNIFY_LIVE_BASE_URL', 'https://api.monnify.com'),
    ],

    'squad' => [
        'base_url' => env('SQUAD_BASE_URL', 'https://sandbox-api-d.squadco.com'),
        'live_base_url' => env('SQUAD_LIVE_BASE_URL', 'https://api-d.squadco.com'),
    ],

    'stripe' => [
        'base_url' => env('STRIPE_BASE_URL', 'https://api.stripe.com/v1'),
    ],

    // Today's USD rates, only for the super admin's regional-price
    // comparison (App\Services\ExchangeRateService). Free, no API key.
    'exchange_rates' => [
        'url' => env('EXCHANGE_RATES_URL', 'https://open.er-api.com/v6/latest/USD'),
    ],

];
