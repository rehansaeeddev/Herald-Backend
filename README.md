# Herald backend (Laravel)

The **backend** for **Herald**, a Shopify embedded app for WhatsApp
(inbox, carts & orders, automations, campaigns).

## Look at it

Two ways to see the frontend. All commands run from the **`Herald fullstack`**
folder that holds both repos.

### Quick — local harness (no admin, no tunnel)

Renders a page with **mock data** so you see layout and components without the
Shopify admin. It stubs App Bridge and mocks the `/api/herald/*` API, so it does
**not** show the admin sidebar nav, real shop data, or the session-token'd API —
use the admin route for those.

```bash
cd Herald && npm run build && cd "../herald backend laravel" && php artisan serve --port=8000
```

Then open, changing the hash to pick the page:

```
http://localhost:8000/frontend/__harness.html#/            (Dashboard)
http://localhost:8000/frontend/__harness.html#/inbox
http://localhost:8000/frontend/__harness.html#/connection
http://localhost:8000/frontend/__harness.html#/templates
http://localhost:8000/frontend/__harness.html#/segments
http://localhost:8000/frontend/__harness.html#/activity
```

### Real — Shopify admin (the actual embedded app)

The full thing: App Bridge, the sidebar nav, real shop data, session tokens.

```bash
cd Herald && npm run build && cd "../herald backend laravel" && php artisan serve --port=8000
```

In a second terminal, start the tunnel (its domain is already `APP_URL` in this
repo's `.env` and `application_url` in `shopify.app.toml`, so no reconfig):

```bash
ngrok http 8000 --url=https://liquid-salad-idealness.ngrok-free.dev
```

Then open the app in the admin (store `oveelab`):

```
https://admin.shopify.com/store/oveelab/apps/5fe819b2ab5d72c8133e106bfb079c57
```

### Watch mode (iterate on the UI)

Rebuilds into `public/frontend` on every change — refresh the admin tab (or the
harness) to see it. Leave Laravel running from above.

```bash
cd Herald && npm run dev:serve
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

## Status

| Phase | Scope | Status |
|---|---|---|
| 1 | Shopify auth (session token, token exchange, expiring tokens), app + GDPR webhooks, embedded shell | ✅ done |
| 2 | Tables + services: contacts, conversations, messages, templates, WhatsApp Cloud API | ✅ done |
| 3 | Orders/checkouts webhooks, Meta webhook, queue jobs + scheduler | ✅ done |
| 4 | React frontend on top of `/api/herald/*` (Polaris web components) | 🟡 item 36 done |
| 5 | AI service (`/api/ai/*`) | |
| 6 | Cutover: point `shopify.app.toml` here, delete the Node server code | |

## Setup

Requirements: PHP 8.3+, Composer.

```bash
composer install
cp .env.example .env        # skip if .env already exists
php artisan key:generate    # skip if APP_KEY is already set
php artisan migrate
php artisan test
php artisan serve           # http://127.0.0.1:8000
```

Fill these in `.env` (same values the Node app uses for its Shopify app):

```
SHOPIFY_API_KEY=            # Client ID
SHOPIFY_API_SECRET=         # Client secret
SHOPIFY_API_VERSION=2026-07 # latest stable Admin API version
SHOPIFY_SCOPES=read_customers,read_orders
SHOPIFY_EXPIRING_OFFLINE_TOKENS=true
```

`APP_KEY` also encrypts the Shopify tokens in the database. Don't change it
once shops are installed.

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
  Services/Shopify/                            JWT check, token exchange/refresh, Admin API
routes/
  api.php        /api/herald/*  (shopify.session)
  webhooks.php   /webhooks/*    (shopify.webhook)
  embedded.php   /, /app/*      (shopify.frame, no session)
tests/Feature/Shopify/                         auth, Admin API, webhooks, shell
```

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

## Trying it inside Shopify admin

Use a development store and the same Partner app as the Node version:

1. In the **`Herald`** repo build the frontend and copy it here (`npm run build`
   there puts it in this repo's `public/frontend`). Then `php artisan serve --port=8000`
   and open a tunnel to it (for example `ngrok http 8000`).
2. Set `APP_URL` in `.env` to the tunnel URL.
3. In Herald's `shopify.app.toml`, point `application_url` and the
   `[auth] redirect_urls` at the tunnel. The webhook URIs are relative, so
   they follow automatically. Then run `shopify app deploy`.
4. Open the app in the store admin. The Herald UI loads with the sidebar nav
   (Dashboard, Connection, Inbox, …); each page is a placeholder until item 38.

Switch the toml back when you want to run the Node version again.

## Performance notes

**List search is a `%term%` LIKE scan.** Inbox / Contacts / Templates search
matches with a leading-wildcard `LIKE`, which **cannot use an index**, so it gets
slower as a shop's rows grow. It's bounded for now by two rules (`App\Support\SearchTerm`):
a minimum of 3 characters (a shorter query returns the normal unfiltered first
page, never a full scan) and cursor pagination with a hard per-page cap (a search
can never return "everything"). That's fine at current scale. If a merchant with
~100k contacts reports slow search, that's the signal to add a proper full-text
index (e.g. MySQL `FULLTEXT`) rather than widening the `LIKE`.

## Continuous integration

`.github/workflows/ci.yml` runs on every push and pull request:

- **`vendor/bin/pint --test`** — code style (fails on any unformatted file).
- **`php artisan test`** — the full PHPUnit suite on an in-memory SQLite DB.

It uses no secrets and makes no calls to Meta or Shopify — the suite fakes all
outbound HTTP. Keep it green before merging.
