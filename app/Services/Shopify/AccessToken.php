<?php

namespace App\Services\Shopify;

use App\Services\Shopify\Exceptions\ShopifyAuthException;
use Carbon\CarbonImmutable;

/** An offline access token as returned by Shopify's token endpoint. */
final readonly class AccessToken
{
    public function __construct(
        public string $accessToken,
        public ?string $scope,
        public ?CarbonImmutable $expiresAt,
        public ?string $refreshToken,
        public ?CarbonImmutable $refreshTokenExpiresAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromResponse(array $data): self
    {
        $token = $data['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new ShopifyAuthException('Shopify returned no access token.');
        }

        $now = CarbonImmutable::now();

        return new self(
            accessToken: $token,
            scope: isset($data['scope']) ? (string) $data['scope'] : null,
            expiresAt: isset($data['expires_in'])
                ? $now->addSeconds((int) $data['expires_in'])
                : null,
            refreshToken: isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            refreshTokenExpiresAt: isset($data['refresh_token_expires_in'])
                ? $now->addSeconds((int) $data['refresh_token_expires_in'])
                : null,
        );
    }
}
