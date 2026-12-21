<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends a single push notification via Firebase Cloud Messaging's HTTP v1
 * API. Deliberately NOT built on kreait/laravel-firebase -- that package
 * pulls in the entire Google Cloud PHP SDK (grpc, protobuf,
 * google/cloud-storage, and more) just to send a message, which both adds
 * a very heavy dependency tree for a narrow need and caused a real
 * Windows file-locking install failure while building this feature. FCM
 * v1 is a plain REST API; the only non-trivial part is exchanging a
 * Google service-account's JSON key for a short-lived OAuth2 bearer
 * token, which plain PHP's own `openssl_sign()` does directly with no
 * SDK at all.
 *
 * Inert by default -- matches this codebase's established pattern for
 * every other opt-in integration (WireGuard/ZeroTier management flags):
 * `services.firebase.credentials` unset means every call here is a
 * logged no-op, never a thrown error, so customer-app auth/notification
 * persistence keeps working perfectly even before a real Firebase
 * project exists.
 */
class FcmPushService
{
    private const TOKEN_CACHE_KEY = 'firebase_fcm_access_token';

    /** Whether a usable service-account key is configured. */
    public function isConfigured(): bool
    {
        return $this->loadCredentials() !== null;
    }

    /**
     * @return array{success: bool, should_prune: bool, error: ?string}
     */
    public function send(string $deviceToken, string $title, string $body, array $data = []): array
    {
        $credentials = $this->loadCredentials();

        if (! $credentials) {
            return ['success' => false, 'should_prune' => false, 'error' => 'Firebase is not configured on the server (FIREBASE_CREDENTIALS).'];
        }

        $accessToken = $this->accessToken($credentials);

        if (! $accessToken) {
            return ['success' => false, 'should_prune' => false, 'error' => 'Google rejected the Firebase service-account key (check the server log for "FCM access token").'];
        }

        try {
            $response = Http::withToken($accessToken)
                ->timeout(10)
                ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                    'message' => [
                        'token' => $deviceToken,
                        'notification' => ['title' => $title, 'body' => $body],
                        // FCM requires `data` to be a JSON object, never an array --
                        // PHP's json_encode([]) always produces `[]`, so an empty
                        // $data has to be cast to force `{}` instead (confirmed
                        // live: a plain empty array here was rejected outright
                        // with "Cannot bind a list to map for field 'data'").
                        'data' => (object) array_map('strval', $data),
                    ],
                ]);

            if ($response->successful()) {
                return ['success' => true, 'should_prune' => false, 'error' => null];
            }

            // FCM's documented signal for "this token is no longer valid" --
            // the app was uninstalled, or the token was rotated by the OS.
            $errorStatus = $response->json('error.status');
            $shouldPrune = $response->status() === 404 || $errorStatus === 'UNREGISTERED' || $errorStatus === 'NOT_FOUND';

            Log::warning('FCM push failed', ['status' => $response->status(), 'body' => $response->body()]);

            return ['success' => false, 'should_prune' => $shouldPrune, 'error' => trim($response->status().' '.($errorStatus ?? '').' '.(string) $response->json('error.message'))];
        } catch (\Throwable $e) {
            Log::warning('FCM push threw an exception', ['error' => $e->getMessage()]);

            return ['success' => false, 'should_prune' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string}|null
     */
    private function loadCredentials(): ?array
    {
        $path = config('services.firebase.credentials');

        if (blank($path) || ! is_readable($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded) || blank($decoded['project_id'] ?? null) || blank($decoded['client_email'] ?? null) || blank($decoded['private_key'] ?? null)) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string}  $credentials
     */
    private function accessToken(array $credentials): ?string
    {
        return Cache::remember(self::TOKEN_CACHE_KEY.':'.$credentials['project_id'], 3000, function () use ($credentials): ?string {
            $jwt = $this->signedJwt($credentials);

            try {
                $response = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

                if (! $response->successful()) {
                    Log::warning('FCM access token exchange rejected', ['status' => $response->status(), 'body' => $response->body()]);

                    return null;
                }

                return $response->json('access_token');
            } catch (\Throwable $e) {
                Log::warning('FCM access token exchange failed', ['error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /**
     * @param  array{client_email: string, private_key: string}  $credentials
     */
    private function signedJwt(array $credentials): string
    {
        $now = time();

        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->base64UrlEncode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $signingInput = "{$header}.{$claims}";
        openssl_sign($signingInput, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256);

        return "{$signingInput}.".$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
