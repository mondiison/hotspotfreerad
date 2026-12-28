<?php

namespace App\Support;

/**
 * Technical detail for super admins, plain words for everyone else
 * (2026-12-28). Raw router/API errors and infrastructure names (RouterOS,
 * RADIUS, tunnels, server commands) are how the platform works inside, so
 * tenants, operators and Clients only ever get a plain explanation.
 */
final class AudienceMessage
{
    public static function for(?object $user, ?string $technical, string $plain): ?string
    {
        if ($technical === null || $technical === '') {
            return null;
        }

        return ($user !== null && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) ? $technical : $plain;
    }
}
