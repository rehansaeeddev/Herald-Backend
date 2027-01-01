# Local development

For an overview, start with the [README](../README.md).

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

In a second terminal, start a tunnel. Use the same domain for `APP_URL` in this
repo's `.env` and for the URLs in Herald's `shopify.app.toml`:

```bash
ngrok http 8000 --url=https://YOUR-NGROK-DOMAIN
```

Then open the app in the admin (replace the store name and client ID with yours):

```
https://admin.shopify.com/store/your-dev-store/apps/YOUR-CLIENT-ID
```

### Watch mode (iterate on the UI)

Rebuilds into `public/frontend` on every change — refresh the admin tab (or the
harness) to see it. Leave Laravel running from above.

```bash
cd Herald && npm run dev:serve
```

## Trying it inside Shopify admin

You need a Shopify development store and your own app in the Partner Dashboard.

1. In the **`Herald`** repo, run `npm run build`. It copies the frontend into this
   repo's `public/frontend`. Then run `php artisan serve --port=8000` here and open
   a tunnel to it (for example `ngrok http 8000`).
2. Set `APP_URL` in `.env` to the tunnel URL.
3. In the `Herald` repo, copy `shopify.app.toml.example` to `shopify.app.toml`. Set
   your client ID, and point `application_url` and the `[auth] redirect_urls` at the
   tunnel. The webhook URIs are relative, so they follow automatically. Then run
   `shopify app deploy`.
4. Open the app in the store admin. Herald loads with its sidebar nav.
