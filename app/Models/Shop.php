<?php

namespace App\Models;

use App\Services\Shopify\AccessToken;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $domain
 * @property string|null $access_token
 * @property Carbon|null $access_token_expires_at
 * @property string|null $refresh_token
 * @property Carbon|null $refresh_token_expires_at
 * @property string|null $scopes
 * @property Carbon|null $installed_at
 * @property Carbon|null $uninstalled_at
 */
class Shop extends Model
{
    use HasFactory;

    protected $fillable = [
        'domain',
        'country_code',
        'name',
        'currency',
        'timezone',
        'access_token',
        'access_token_expires_at',
        'refresh_token',
        'refresh_token_expires_at',
        'scopes',
        'installed_at',
        'uninstalled_at',
        'last_webhook_received_at',
        'last_webhook_topic',
        'setup_dismissed_at',
        'plan',
        'billing_status',
        'subscription_id',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected function casts(): array
    {
        return [
            // Encrypted at rest with APP_KEY (Shopify App Store requirement).
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'installed_at' => 'datetime',
            'uninstalled_at' => 'datetime',
            'last_webhook_received_at' => 'datetime',
            'setup_dismissed_at' => 'datetime',
        ];
    }

    public function isInstalled(): bool
    {
        return $this->access_token !== null && $this->uninstalled_at === null;
    }

    /**
     * How long a queued send stays valid before it expires — the shop's own
     * Settings → Sending value, or the app default. Used by every enqueue site to
     * stamp scheduled_sends.expires_at.
     */
    public function sendExpiryHours(): int
    {
        return (int) ($this->whatsappConnection?->send_expiry_hours ?? config('whatsapp.send_ttl_hours', 24));
    }

    /** True when the access token is missing or (about to be) expired. */
    public function accessTokenNeedsRefresh(): bool
    {
        if ($this->access_token === null) {
            return true;
        }

        if ($this->access_token_expires_at === null) {
            return false; // non-expiring token
        }

        return $this->access_token_expires_at
            ->lte(now()->addSeconds((int) config('shopify.refresh_margin', 60)));
    }

    public function canRefresh(): bool
    {
        return $this->refresh_token !== null
            && ($this->refresh_token_expires_at === null || $this->refresh_token_expires_at->isFuture());
    }

    /**
     * Can we call the Admin API for this shop without a fresh session token?
     * Either the access token is still valid, or we can refresh it.
     */
    public function hasUsableToken(): bool
    {
        return $this->isInstalled()
            && (! $this->accessTokenNeedsRefresh() || $this->canRefresh());
    }

    public function applyAccessToken(AccessToken $token): void
    {
        $this->fill([
            'access_token' => $token->accessToken,
            'access_token_expires_at' => $token->expiresAt,
            // Shopify rotates the refresh token; keep the old one if none came back.
            'refresh_token' => $token->refreshToken ?? $this->refresh_token,
            'refresh_token_expires_at' => $token->refreshToken !== null
                ? $token->refreshTokenExpiresAt
                : $this->refresh_token_expires_at,
            'scopes' => $token->scope ?? $this->scopes,
        ]);
    }

    /**
     * Drop the tokens but keep the shop installed; the next session token
     * will run token exchange again.
     */
    public function forgetTokens(): void
    {
        $this->forceFill([
            'access_token' => null,
            'access_token_expires_at' => null,
            'refresh_token' => null,
            'refresh_token_expires_at' => null,
        ])->save();
    }

    public function markUninstalled(): void
    {
        $this->uninstalled_at = now();
        $this->forgetTokens();
    }

    // ---- WhatsApp / inbox relations -------------------------------------

    public function whatsappConnection(): HasOne
    {
        return $this->hasOne(WhatsappConnection::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    public function contactImports(): HasMany
    {
        return $this->hasMany(ContactImport::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(Template::class);
    }

    public function activityEvents(): HasMany
    {
        return $this->hasMany(ActivityEvent::class);
    }

    // ---- Phase 3 -----------------------------------------------------------

    public function checkouts(): HasMany
    {
        return $this->hasMany(Checkout::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function productVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function automations(): HasMany
    {
        return $this->hasMany(Automation::class);
    }

    public function segments(): HasMany
    {
        return $this->hasMany(Segment::class);
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function scheduledSends(): HasMany
    {
        return $this->hasMany(ScheduledSend::class);
    }

    /** Shopify webhooks that failed the HMAC check — the dashboard health signal. */
    public function webhookRejections(): HasMany
    {
        return $this->hasMany(WebhookRejection::class);
    }
}
