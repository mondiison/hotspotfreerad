<?php

namespace App\Models;

use App\Support\WireGuardKeyPair;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Router extends Model
{
    use SoftDeletes;

    /**
     * Fixed local RouterOS username the generated scripts provision for
     * read-only API access (monitoring, Wi-Fi scan, topology). Only the
     * password varies per router.
     */
    public const API_USERNAME = 'mmsradius-api';

    public const API_PORT = 8728;

    /**
     * A second, deliberately minimal RouterOS account for a human admin to
     * log into Winbox/SSH/WebFig directly -- distinct from API_USERNAME
     * (this app's own operational connection, whose policy denies those
     * connection methods entirely). See
     * MikroTikProvisioningService::viewerGroupPolicy().
     */
    public const VIEWER_USERNAME = 'mmsradius-viewer';

    public const VIEWER_WINBOX_PORT = 8291;

    public const VIEWER_SSH_PORT = 22;

    /**
     * The external port range the VPS's own public IP forwards into a
     * router's internal :22 (see RemoteSshForwardService). Deliberately
     * far from any well-known/commonly-scanned range.
     */
    public const REMOTE_SSH_PORT_BASE = 22000;

    protected $guarded = [];

    protected $hidden = [
        'shared_secret',
        'wireguard_private_key',
        'api_password',
        'viewer_password',
    ];

    /**
     * `tunnel_mode` also defaults to 'wireguard' at the DB level (the migration's
     * column default), but that alone only helps a row re-fetched from the
     * database -- it does nothing for a `new Router([...])` instance that's never
     * saved (used throughout this app's test suite to exercise script generation
     * without touching the DB) or for the in-memory model returned by create()
     * itself (Eloquent never re-fetches after INSERT). A model-level attribute
     * default covers both: it's applied before fill(), so an explicitly passed
     * tunnel_mode still overrides it normally.
     */
    protected $attributes = [
        'tunnel_mode' => 'wireguard',
    ];

    protected function casts(): array
    {
        return [
            'shared_secret' => 'encrypted',
            'wireguard_private_key' => 'encrypted',
            'api_password' => 'encrypted',
            'viewer_password' => 'encrypted',
            'provisioning_settings' => 'array',
            'is_online' => 'boolean',
            'last_seen_at' => 'datetime',
            'zerotier_authorized_at' => 'datetime',
            'auto_provisioned_at' => 'datetime',
            'content_filter_synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Router $router): void {
            if (blank($router->wireguard_private_key)) {
                $keyPair = WireGuardKeyPair::generate();
                $router->wireguard_private_key = $keyPair['private'];
                $router->wireguard_public_key = $keyPair['public'];
            }

            if (blank($router->api_password)) {
                $router->api_username = self::API_USERNAME;
                $router->api_password = Str::random(32);
                $router->api_port = self::API_PORT;
            }

            if (blank($router->viewer_password)) {
                $router->viewer_username = self::VIEWER_USERNAME;
                $router->viewer_password = Str::random(24);
            }

            // Backs the "scan this QR at the shop" self-service link
            // (MikroTikProvisioningService::connectUrl()) -- a short, random,
            // unguessable token rather than exposing nas_identifier (already
            // semi-public via the captive-portal redirect, but not something
            // worth making trivially enumerable in a printed/bookmarkable URL)
            // or the numeric id directly.
            if (blank($router->public_token)) {
                $router->public_token = Str::random(22);
            }

            if (blank($router->remote_ssh_port)) {
                $router->remote_ssh_port = self::nextRemoteSshPort();
            }

            // The `tunnel_mode` column defaults to 'wireguard' at the DB level too, but
            // that alone only helps a *freshly queried* model -- Eloquent never re-fetches
            // a row after INSERT, so an in-memory $router used immediately after create()
            // (the common case: RouterManagementService::create() passes the same instance
            // straight into script generation) would otherwise read tunnel_mode as null,
            // not 'wireguard', breaking every in_array($router->tunnel_mode, [...]) check
            // in MikroTikProvisioningService/RouterOsConnectionService. Set explicitly here
            // for the same reason the WireGuard keypair/API credentials are.
            if (blank($router->tunnel_mode)) {
                $router->tunnel_mode = 'wireguard';
            }
        });
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * Backfills the viewer account for a router created before this field
     * existed -- the `creating()` hook above only ever fires on INSERT, so
     * an already-saved router otherwise stays permanently blank here. Used
     * by Api\RouterConsoleController::credentials() the moment the mobile
     * app first asks for them.
     */
    public function ensureViewerCredentials(): void
    {
        if (filled($this->viewer_password)) {
            return;
        }

        $this->forceFill([
            'viewer_username' => self::VIEWER_USERNAME,
            'viewer_password' => Str::random(24),
        ])->save();
    }

    /**
     * Backfills a router created before this feature existed -- same
     * "creating() only fires on INSERT" reasoning as ensureViewerCredentials()
     * above. Used by both RouterController::credentials() endpoints.
     */
    public function ensureRemoteSshPort(): void
    {
        if (filled($this->remote_ssh_port)) {
            return;
        }

        $this->forceFill(['remote_ssh_port' => self::nextRemoteSshPort()])->save();
    }

    /**
     * A plain max()+1 allocator -- this app's own documented scale (tens
     * to low hundreds of routers per CLAUDE.md) never makes a gap-filling
     * allocator worth the extra complexity, the same reasoning this
     * codebase already applies to its other simple sequential concerns.
     */
    private static function nextRemoteSshPort(): int
    {
        // withTrashed(): an archived router still holds its port (unique index).
        $highest = self::withTrashed()->max('remote_ssh_port');

        return $highest ? $highest + 1 : self::REMOTE_SSH_PORT_BASE;
    }
}
