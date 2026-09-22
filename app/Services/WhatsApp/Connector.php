<?php

namespace App\Services\WhatsApp;

use App\Models\Shop;
use App\Models\WhatsappConnection;
use App\Services\WhatsApp\Concerns\InteractsWithGraphApi;
use App\Services\WhatsApp\Exceptions\WhatsAppApiException;
use App\Services\WhatsApp\Exceptions\WhatsAppForeignToken;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConfigured;
use App\Services\WhatsApp\Exceptions\WhatsAppNotConnected;
use App\Services\WhatsApp\Exceptions\WhatsAppNumberTaken;
use App\Services\WhatsApp\Exceptions\WhatsAppReauthRequired;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Connect / refresh / disconnect a shop's WhatsApp account against Meta's Graph
 * API. The OAuth calls use the app credentials; onboarding and disconnect use
 * the connection's own token. All requests go through the shared trait so error
 * mapping stays in one place.
 */
final class Connector
{
    use InteractsWithGraphApi;

    /**
     * Embedded Signup: exchange the authorization code for a token, read its
     * real expiry, then run onboarding. A failed exchange throws (the code lives
     * ~30s — there is no "pending" for it); onboarding failure lands as pending.
     */
    public function connectViaEmbeddedSignup(
        Shop $shop,
        string $code,
        ?string $phoneNumberId = null,
        ?string $wabaId = null,
        bool $coexistence = false,
    ): WhatsappConnection {
        $token = $this->exchangeCodeForToken($code);
        $expiresAt = $this->tokenExpiry($token);

        // Coexistence returns only a waba_id — resolve the already-registered number.
        if ($phoneNumberId === null && $wabaId !== null) {
            $phoneNumberId = $this->fetchFirstPhoneNumberId($wabaId, $token);
        }

        return $this->store($shop, [
            'connected_via' => $coexistence ? 'coexistence' : 'embedded_signup',
            'phone_number_id' => $phoneNumberId,
            'waba_id' => $wabaId,
            'access_token' => $token,
            'token_expires_at' => $expiresAt,
        ], register: ! $coexistence);
    }

    /**
     * Manual paste of an existing number + token (a dev tool). The token must
     * belong to Herald's Meta app — webhooks follow the token's app, so a token
     * from another app could send but never receive. Registration is skipped;
     * onboarding checks the number is already on the Cloud API instead.
     */
    public function connectManually(Shop $shop, string $phoneNumberId, string $wabaId, string $accessToken): WhatsappConnection
    {
        try {
            $info = $this->debugToken($accessToken);
        } catch (WhatsAppApiException) {
            throw new WhatsAppForeignToken('This token could not be verified with Meta.');
        }

        if (! (bool) data_get($info, 'data.is_valid', false)
            || (string) data_get($info, 'data.app_id', '') !== (string) config('whatsapp.app_id')) {
            throw new WhatsAppForeignToken('This token belongs to a different Meta app.');
        }

        return $this->store($shop, [
            'connected_via' => 'manual',
            'phone_number_id' => $phoneNumberId,
            'waba_id' => $wabaId,
            'access_token' => $accessToken,
            'token_expires_at' => $this->expiryFromDebug($info),
        ], register: false);
    }

    /** Re-run onboarding for a pending connection (reuses the stored token + PIN). */
    public function retryOnboarding(WhatsappConnection $connection): WhatsappConnection
    {
        if (blank($connection->access_token)) {
            throw new WhatsAppNotConnected('There is no token to retry onboarding with.');
        }

        return $this->onboard($connection, register: $connection->connected_via === 'embedded_signup');
    }

    /**
     * Refresh a token that has a real expiry within the threshold. Best-effort:
     * on failure the current token is kept. Returns whether it refreshed.
     */
    public function refreshTokenIfNeeded(WhatsappConnection $connection): bool
    {
        if (blank($connection->access_token) || $connection->token_expires_at === null) {
            return false; // no token, or a non-expiring (permanent) token
        }

        $threshold = now()->addDays((int) config('whatsapp.refresh_threshold_days', 7));
        if ($connection->token_expires_at->greaterThan($threshold)) {
            return false;
        }

        $token = $this->exchangeForLongLivedToken($connection->access_token);
        if ($token === null) {
            return false;
        }

        $connection->update([
            'access_token' => $token,
            'token_expires_at' => $this->tokenExpiry($token),
        ]);

        return true;
    }

    /**
     * Confirm the token is still valid. On an invalid token (Meta code 190/0, or
     * is_valid=false) mark the connection reauth_required and log it. Otherwise
     * keep the stored expiry in sync. Returns whether the token is healthy.
     */
    public function healthCheck(WhatsappConnection $connection): bool
    {
        if (blank($connection->access_token)) {
            return false;
        }

        try {
            $data = $this->debugToken((string) $connection->access_token);
        } catch (WhatsAppReauthRequired $e) {
            $this->markReauthRequired($connection, $e->getMessage());

            return false;
        }

        if (! (bool) data_get($data, 'data.is_valid', false)) {
            $this->markReauthRequired($connection, 'The WhatsApp token is no longer valid.');

            return false;
        }

        $expiresAt = (int) data_get($data, 'data.expires_at', 0);
        $connection->update(['token_expires_at' => $expiresAt > 0 ? Carbon::createFromTimestamp($expiresAt) : null]);

        return true;
    }

    public function markReauthRequired(WhatsappConnection $connection, string $reason): void
    {
        $connection->update(['status' => 'reauth_required', 'status_reason' => $reason]);
        $this->logEvent($connection->shop, 'critical', 'WhatsApp needs reconnecting: '.$reason);
    }

    /**
     * Disconnect: best-effort unsubscribe, then release the number and token.
     * Profile, policy and message history are kept; we never deregister.
     */
    public function disconnect(Shop $shop): void
    {
        $connection = $shop->whatsappConnection;
        if ($connection === null) {
            return;
        }

        if (filled($connection->waba_id) && filled($connection->access_token)) {
            $this->unsubscribeApp((string) $connection->waba_id, (string) $connection->access_token);
        }

        $connection->update([
            'status' => 'disconnected',
            'status_reason' => null,
            'phone_number_id' => null,
            'waba_id' => null,
            'access_token' => null,
            'token_expires_at' => null,
            // registration_pin (and the number it belongs to) are kept on
            // purpose: Meta remembers the two-step PIN on the number, so
            // reconnecting the same number must reuse the same PIN — a fresh
            // one is rejected with #133005.
        ]);

        $this->logEvent($shop, 'info', 'WhatsApp disconnected.');
    }

    // ---- internals --------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(Shop $shop, array $attributes, bool $register): WhatsappConnection
    {
        $phoneNumberId = $attributes['phone_number_id'] ?? null;
        $this->ensureNumberFree($shop, $phoneNumberId);

        // Fresh read so a relation loaded earlier in the request can't hand us a
        // stale PIN.
        $existing = $shop->whatsappConnection()->first();

        // Meta keeps a number's two-step PIN across disconnects, so reuse our
        // stored PIN only when reconnecting the same number; a different number
        // (or none resolved) starts with a fresh PIN.
        $reusePin = $existing !== null
            && filled($existing->registration_pin)
            && $phoneNumberId !== null
            && $existing->registration_pin_number_id === $phoneNumberId;

        $connection = $shop->whatsappConnection()->updateOrCreate([], array_merge($attributes, [
            'status' => 'pending',
            'status_reason' => null,
            'registration_pin' => $reusePin ? $existing->registration_pin : $this->generatePin(),
            'registration_pin_number_id' => $phoneNumberId,
        ]));

        return $this->onboard($connection, $register);
    }

    private function onboard(WhatsappConnection $connection, bool $register): WhatsappConnection
    {
        try {
            $this->subscribeApp((string) $connection->waba_id, (string) $connection->access_token);

            if ($register) {
                $this->registerPhone(
                    (string) $connection->phone_number_id,
                    (string) $connection->registration_pin,
                    (string) $connection->access_token,
                );
            } elseif ($connection->connected_via === 'manual' && ! $this->numberOnCloudApi($connection)) {
                // A pasted number not yet on the Cloud API. Don't register it —
                // that could break the merchant's number; ask them to do it.
                $connection->update([
                    'status' => 'pending',
                    'status_reason' => 'Register this number in WhatsApp Manager first.',
                ]);
                $this->logEvent($connection->shop, 'attention', 'WhatsApp number is not on the Cloud API yet.');

                return $connection->refresh();
            }

            $connection->update(['status' => 'connected', 'status_reason' => null]);
            $this->logEvent($connection->shop, 'success', 'WhatsApp connected.');
        } catch (WhatsAppReauthRequired $e) {
            // An invalid/expired token during onboarding is a reauth, not a
            // registration failure.
            $this->markReauthRequired($connection, __('errors.reauth_required'));
        } catch (WhatsAppApiException $e) {
            $this->markOnboardingFailed($connection, $e);
        }

        return $connection->refresh();
    }

    /**
     * Retry the /register step with a merchant-supplied two-step PIN — used to
     * recover a pin_incorrect connection whose number already had a PIN we don't
     * hold. On success the PIN is stored (encrypted) for this number. The PIN is
     * never logged or returned. There is no auto-retry: #133005 is not transient,
     * and repeated wrong-PIN attempts can get the number temporarily locked.
     */
    public function registerWithPin(WhatsappConnection $connection, string $pin): WhatsappConnection
    {
        if (blank($connection->access_token) || blank($connection->phone_number_id)) {
            throw new WhatsAppNotConnected('There is no pending number to set up.');
        }

        try {
            $this->registerPhone(
                (string) $connection->phone_number_id,
                $pin,
                (string) $connection->access_token,
            );

            $connection->update([
                'status' => 'connected',
                'status_reason' => null,
                'registration_pin' => $pin,
                'registration_pin_number_id' => $connection->phone_number_id,
            ]);
            $this->logEvent($connection->shop, 'success', 'WhatsApp connected.');
        } catch (WhatsAppApiException $e) {
            $this->markOnboardingFailed($connection, $e);
        }

        return $connection->refresh();
    }

    /**
     * Record an onboarding failure as a merchant-facing code (never raw Meta
     * text). A PIN mismatch (#133005) is its own recoverable state; anything
     * else is a generic registration failure.
     */
    private function markOnboardingFailed(WhatsappConnection $connection, WhatsAppApiException $e): void
    {
        $code = $e->isPinMismatch() ? 'connection.pin_incorrect' : 'connection.registration_failed';
        $status = $e->isPinMismatch() ? 'pin_incorrect' : 'pending';

        $connection->update(['status' => $status, 'status_reason' => $code]);
        $this->logEvent($connection->shop, 'attention', 'WhatsApp setup did not finish: '.__("errors.{$code}"));
    }

    private function ensureNumberFree(Shop $shop, ?string $phoneNumberId): void
    {
        if ($phoneNumberId === null) {
            return;
        }

        $taken = WhatsappConnection::query()
            ->where('phone_number_id', $phoneNumberId)
            ->where('shop_id', '!=', $shop->id)
            ->exists();

        if ($taken) {
            throw new WhatsAppNumberTaken("Phone number {$phoneNumberId} is already connected to another shop.");
        }
    }

    private function exchangeCodeForToken(string $code): string
    {
        [$appId, $appSecret] = $this->appCredentials();

        $data = $this->graphRequest(fn () => $this->http()->get($this->graphUrl('oauth/access_token'), [
            'client_id' => $appId,
            'client_secret' => $appSecret,
            'code' => $code,
        ]));

        $token = (string) data_get($data, 'access_token', '');
        if ($token === '') {
            throw new WhatsAppApiException('WhatsApp code exchange returned no access token.');
        }

        return $token;
    }

    private function exchangeForLongLivedToken(string $token): ?string
    {
        [$appId, $appSecret] = $this->appCredentials();

        try {
            $data = $this->graphRequest(fn () => $this->http()->get($this->graphUrl('oauth/access_token'), [
                'grant_type' => 'fb_exchange_token',
                'client_id' => $appId,
                'client_secret' => $appSecret,
                'fb_exchange_token' => $token,
            ]));
        } catch (WhatsAppApiException) {
            return null; // best-effort; keep the current token
        }

        $new = (string) data_get($data, 'access_token', '');

        return $new !== '' ? $new : null;
    }

    /** Reads the token's real expiry via debug_token. 0/missing means non-expiring. */
    private function tokenExpiry(string $token): ?Carbon
    {
        return $this->expiryFromDebug($this->debugToken($token));
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function expiryFromDebug(array $info): ?Carbon
    {
        $expiresAt = (int) data_get($info, 'data.expires_at', 0);

        return $expiresAt > 0 ? Carbon::createFromTimestamp($expiresAt) : null;
    }

    /** Whether the phone number is live on the Cloud API (Meta's platform_type). */
    private function numberOnCloudApi(WhatsappConnection $connection): bool
    {
        $data = $this->graphRequest(fn () => $this->http()->withToken((string) $connection->access_token)->get(
            $this->graphUrl((string) $connection->phone_number_id),
            ['fields' => 'platform_type'],
        ));

        return data_get($data, 'platform_type') === 'CLOUD_API';
    }

    /**
     * @return array<string, mixed>
     */
    private function debugToken(string $token): array
    {
        [$appId, $appSecret] = $this->appCredentials();

        return $this->graphRequest(fn () => $this->http()->get($this->graphUrl('debug_token'), [
            'input_token' => $token,
            'access_token' => "{$appId}|{$appSecret}",
        ]));
    }

    private function fetchFirstPhoneNumberId(string $wabaId, string $token): ?string
    {
        try {
            $data = $this->graphRequest(fn () => $this->http()->withToken($token)->get(
                $this->graphUrl("{$wabaId}/phone_numbers"),
                ['fields' => 'id,display_phone_number'],
            ));
        } catch (WhatsAppApiException) {
            return null;
        }

        $id = data_get($data, 'data.0.id');

        return $id !== null ? (string) $id : null;
    }

    private function subscribeApp(string $wabaId, string $token): void
    {
        $this->graphRequest(fn () => $this->http()->withToken($token)->post($this->graphUrl("{$wabaId}/subscribed_apps")));
    }

    private function unsubscribeApp(string $wabaId, string $token): void
    {
        try {
            $this->graphRequest(fn () => $this->http()->withToken($token)->delete($this->graphUrl("{$wabaId}/subscribed_apps")));
        } catch (WhatsAppApiException) {
            // best-effort on disconnect
        }
    }

    private function registerPhone(string $phoneNumberId, string $pin, string $token): void
    {
        $this->graphRequest(fn () => $this->http()->withToken($token)->asJson()->post(
            $this->graphUrl("{$phoneNumberId}/register"),
            ['messaging_product' => 'whatsapp', 'pin' => $pin],
        ));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function appCredentials(): array
    {
        $id = config('whatsapp.app_id');
        $secret = config('whatsapp.app_secret');

        if (blank($id) || blank($secret)) {
            Log::error('WhatsApp app credentials (WHATSAPP_APP_ID / WHATSAPP_APP_SECRET) are not configured.');

            throw new WhatsAppNotConfigured('WhatsApp app credentials are not configured.');
        }

        return [(string) $id, (string) $secret];
    }

    private function http(): PendingRequest
    {
        return Http::timeout((int) config('whatsapp.http_timeout', 20));
    }

    private function generatePin(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function logEvent(?Shop $shop, string $tone, string $text): void
    {
        $shop?->activityEvents()->create(['category' => 'system', 'tone' => $tone, 'text' => $text]);
    }
}
