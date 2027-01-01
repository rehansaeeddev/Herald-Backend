# Backend architecture

For an overview, start with the [README](../README.md).

## How auth works

There are no cookies: the app runs inside Shopify admin's iframe.

1. Shopify loads `/` (or `/app/...`) → `EmbeddedAppController` returns the shell
   with App Bridge. `ShopifyFrameHeaders` allows only that shop's admin to
   frame it.
2. The page calls `/api/herald/*`. App Bridge adds
   `Authorization: Bearer <session token>` automatically.
3. `VerifyShopifySessionToken` → `ShopAuthenticator` checks the JWT (HS256,
   `aud`, `iss`/`dest`, exp/nbf). A new or reinstalled shop gets an offline
   token via **token exchange** (managed installation, no install route).
4. The current shop is in `$request->attributes->get('shop')`.
5. `AdminApi::graphql($shop, ...)` calls the Admin API. `AccessTokens` refreshes the
   1-hour access token with the refresh token when needed, and saves the
   rotated refresh token.
6. On any auth failure the API answers `401` with
   `X-Shopify-Retry-Invalid-Session-Request: 1`; App Bridge retries with a
   fresh session token.

Webhooks (`/webhooks/*`) are checked by `VerifyShopifyWebhook`, which runs an
HMAC-SHA256 over the raw body with the client secret. The URIs match Herald's
`shopify.app.toml`.

## Layout

```
app/
  Http/Controllers/EmbeddedAppController.php   embedded shell
  Http/Controllers/Herald/                     /api/herald/* controllers
  Http/Controllers/Webhooks/                   Shopify webhooks
  Http/Middleware/                             session token, webhook HMAC, CSP
  Models/Shop.php                              installed stores + encrypted tokens
  Services/Shopify/                            JWT check, token exchange/refresh, Admin API, catalog, billing
  Services/WhatsApp/                           Cloud API client, connect flow, inbox, templates, media
  Services/Commerce/                           send queue, automations, campaigns, segments, cart metrics
  Services/Contacts/                           contact directory and CSV import
  Services/Ai/                                 reply suggestions and the auto-reply policy
  Jobs/                                        queued webhook, import, sync and send work
routes/
  api.php        /api/herald/*  (shopify.session)
  webhooks.php   /webhooks/*    (shopify.webhook)
  embedded.php   /, /app/*      (shopify.frame, no session)
tests/Feature/Shopify/                         auth, Admin API, webhooks, shell
```

## One repo per side (locked)

- **`herald backend laravel`** (this repo) = **backend only** — the Laravel API
  and the embedded shell. No frontend source lives here.
- **`Herald`** (separate repo) = **frontend only** — the React SPA source.

The frontend's Vite build is copied into this repo's `public/frontend/` (build
output, gitignored — never source). The embedded shell reads that build's own
manifest (`public/frontend/manifest.json`) and injects its entry chunk; if it's
missing the shell returns **503**. Same origin is required so App Bridge keeps
injecting the session token — Laravel serves the built files, never a separate
domain/CDN.

**Serving note:** assets live under `/frontend/*` (a plain static path), kept
deliberately separate from the `/app` route. `/app` and `/app/*` are pure Laravel
routes — the shell, its redirect, CSP, and the deep-link catch-all. Assets must
**not** share the `/app` prefix: a `public/app/` directory would be matched as a
static file first (both `php artisan serve` and nginx `try_files $uri`) and
shadow the `/app` route, so bare `/app` would 404/403 instead of serving the
shell. That is why the build is served from `/frontend`, never `/app`.

## Frontend

The React SPA lives in the separate **`Herald`** repo (see its README). Here, the
backend only:

- **Redirects** `/` → `/app` (keeping the whole query string — App Bridge needs
  `host`, `shop`, `id_token`, `hmac`), and serves the embedded shell for every
  `/app/*` path (deep links + hard refresh).
- **Reads the frontend build's manifest** (`public/frontend/manifest.json`) in
  `EmbeddedAppController` and injects its entry chunk (`file` + every `css`).
  Missing build → **503** with a dev-vs-prod message (a merchant is never told to
  run npm), logged. Shell HTML is sent `no-store`; the hashed assets cache forever.
- Stamps **both** the frontend SHA (from `public/frontend/build-info.json`) and
  this backend's SHA into the shell as meta tags.

To try it end to end you first build the frontend in the `Herald` repo and copy
its `dist` here (`HERALD_BACKEND_PUBLIC` points at this repo's `public/frontend`).

## Performance notes

**List search is a `%term%` LIKE scan.** Inbox / Contacts / Templates search
matches with a leading-wildcard `LIKE`, which **cannot use an index**, so it gets
slower as a shop's rows grow. It's bounded for now by two rules (`App\Support\SearchTerm`):
a minimum of 3 characters (a shorter query returns the normal unfiltered first
page, never a full scan) and cursor pagination with a hard per-page cap (a search
can never return "everything"). That's fine at current scale. If a merchant with
~100k contacts reports slow search, that's the signal to add a proper full-text
index (e.g. MySQL `FULLTEXT`) rather than widening the `LIKE`.
