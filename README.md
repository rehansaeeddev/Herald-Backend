# Herald backend (Laravel)

The single backend for **Herald**, a Shopify embedded app for WhatsApp
(inbox, carts & orders, automations, campaigns). It replaces the Node server
inside the `Herald` app; that folder will keep only the React UI, which this
backend serves.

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

## Frontend (embedded React app)

The UI is a React SPA (Vite) that Laravel serves — no separate frontend server.

- **Stack:** React 19 + React Router 7 (client-side, basename `/app`) + TypeScript.
  **Polaris web components** (`<s-*>`) and **App Bridge** (`<ui-nav-menu>`) load
  from Shopify's CDN in `resources/views/embedded.blade.php`; there is no
  `@shopify/polaris` React package.
- **Source:** `resources/js/` — `app.tsx` (entry + router), `layout/AppLayout.tsx`
  (nav + `<Outlet>`), `pages/*` (one per screen), `components/ErrorBoundary.tsx`.
- **Serving:** Shopify opens the app at `/`; Laravel redirects to `/app` keeping
  the whole query string, and every `/app/*` path returns the same shell (`@vite`
  + `<div id="root">`). React Router handles the rest, including deep links and a
  "page not found" catch-all.
- **Auth:** page code calls `/api/herald/*` with plain `fetch`; App Bridge adds
  the session token automatically.

### Build & dev

```bash
npm install
npm run build      # production assets → public/build
npm run typecheck  # tsc --noEmit
npm run dev        # Vite dev server + HMR
```

### Loading inside the Shopify admin iframe

The admin frames the app over **https** (your tunnel domain), so a Vite **dev**
server on `http://localhost:5173` is blocked as **mixed content** — `npm run dev`
alone won't render inside the admin. Load it with a **production build** instead:

```bash
npm run build      # then open the app in the admin
```

The built assets are served **same-origin** by Laravel, so there's no mixed
content. Live HMR inside the iframe means exposing Vite over the same tunnel —
that's wired up by the combined dev command in **item 40**.

## Trying it inside Shopify admin

Use a development store and the same Partner app as the Node version:

1. `npm run build` (build the SPA), then `php artisan serve --port=8000` and open
   a tunnel to it (for example `ngrok http 8000`).
2. Set `APP_URL` in `.env` to the tunnel URL.
3. In Herald's `shopify.app.toml`, point `application_url` and the
   `[auth] redirect_urls` at the tunnel. The webhook URIs are relative, so
   they follow automatically. Then run `shopify app deploy`.
4. Open the app in the store admin. The Herald UI loads with the sidebar nav
   (Dashboard, Connection, Inbox, …); each page is a placeholder until item 38.

Switch the toml back when you want to run the Node version again.
