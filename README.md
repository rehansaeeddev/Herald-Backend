# Herald (backend)

Herald is a Shopify app that lets a store talk to its customers on WhatsApp. Merchants can answer chats, recover abandoned carts, confirm cash-on-delivery orders and send campaigns without leaving the Shopify admin. This repo is the Laravel backend, and the React interface is in [herald](https://github.com/rehansaeeddev/herald).

## Status: paused

Development is paused. Herald was **not launched on the Shopify App Store**.

**Finished**

- Shopify sign-in, encrypted access tokens, and app and privacy (GDPR) webhooks
- WhatsApp messaging: inbox, media, templates, delivery statuses and STOP/START opt-outs
- Contacts, segments, campaigns, automations, cart recovery and cash-on-delivery confirmation
- A send queue that checks consent, cart status and quiet hours before each message
- AI reply suggestions, automatic replies while the team is away, and handover to a person
- A local copy of the product catalog, kept up to date from Shopify
- Automated tests and code style checks in CI

**Not finished**

- **WhatsApp signup:** there is a known unfinished fix. The frontend's signup button uses Meta's Graph API v23.0, while this backend uses v26.0. The two still need to be aligned.
- **Billing:** the Shopify billing flow is built, but no plans or prices are set, and plan limits are not enforced. The subscription webhook still has to be registered in the app config.
- **Launch work:** Shopify approval for protected customer data, production hosting, final deployment and App Store submission.
- **Not built:** a dedicated AI chatbot page, creating template headers, linking revenue to campaigns, and exporting all contacts.

See [TASKS.md](TASKS.md) for the full roadmap and the [pre-launch checklist](docs/deploy/pre-launch-checklist.md) for what a launch would need.

## Features

- **Inbox API:** conversations, replies, media and read status, with WhatsApp's 24-hour reply rule enforced.
- **WhatsApp connection:** Meta Embedded Signup, token refresh and connection health checks.
- **Templates:** sync with Meta, create, edit, submit for review and test.
- **Contacts:** search, CSV import, consent tracking, and customer data export and deletion.
- **Carts and orders:** Shopify webhooks, import of recent orders and carts, recovery messages and cash-on-delivery replies.
- **Campaigns and automations:** scheduled sending with duplicate protection, expiry and quiet hours.
- **AI assistant:** answers based on store FAQs, orders, and live prices and stock. It hands the chat to a person when it is not confident.
- **Dashboard and analytics:** figures calculated from stored messages, carts and orders.

## Tech stack

- PHP 8.3+ and Laravel 13
- SQLite for development and tests. MySQL is planned for production.
- Laravel queues and scheduler
- Shopify Admin GraphQL API and webhooks
- Meta WhatsApp Cloud API
- Any OpenAI-compatible AI service, with Groq as the default
- PHPUnit and Laravel Pint

## How the two repos work together

| Repo | Job |
|---|---|
| **Herald-Backend** (this one) | The API, database, webhooks, message sending and AI |
| **[herald](https://github.com/rehansaeeddev/herald)** | The user interface |

1. The frontend build is copied into this repo's `public/frontend` folder.
2. Laravel serves it inside the Shopify admin at `/app`.
3. The frontend calls `/api/herald/*` and `/api/ai/*` with a Shopify session token, which this backend checks on every request.
4. Shopify and Meta send events to `/webhooks/*`. Each one is checked with a signature before it is processed.

## How to run it

You need PHP 8.3 or newer and Composer. To build the interface you also need Node 22.22.2 or newer.

Clone both repos into one folder. The folder names matter, because the frontend build is copied to `../herald backend laravel`:

```bash
git clone https://github.com/rehansaeeddev/Herald-Backend.git "herald backend laravel"
git clone https://github.com/rehansaeeddev/herald.git Herald
```

Set up the backend:

```bash
cd "herald backend laravel"
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan test
```

Build the interface and start the server:

```bash
cd ../Herald && npm install && npm run build
cd "../herald backend laravel" && php artisan serve --port=8000
```

Open `http://localhost:8000/frontend/__harness.html#/inbox` to see the interface with sample data. This needs no Shopify account.

### Running it with Shopify and WhatsApp

Add your own values to `.env`. Never commit this file.

| Variable | Purpose |
|---|---|
| `APP_URL` | Your public HTTPS address |
| `SHOPIFY_API_KEY`, `SHOPIFY_API_SECRET` | Shopify app client ID and secret |
| `SHOPIFY_API_VERSION` | `2026-07`. It must match the frontend's `shopify.app.toml`. |
| `SHOPIFY_SCOPES` | `read_customers,read_orders,read_products,read_inventory` |
| `WHATSAPP_APP_ID`, `WHATSAPP_APP_SECRET`, `META_CONFIG_ID` | Meta app and Embedded Signup settings |
| `WHATSAPP_VERIFY_TOKEN` | Checks Meta's webhook setup request |
| `AI_API_KEY` | Optional. AI features stay off without it. |

`APP_KEY` encrypts the saved Shopify and WhatsApp tokens, so do not change it after a store is connected.

Webhooks and scheduled messages also need these two processes, each in its own terminal:

```bash
php artisan queue:work
```

```bash
php artisan schedule:work
```

The [local development guide](docs/local-development.md) covers the tunnel and Shopify admin setup.

## More documentation

- [Local development](docs/local-development.md): preview, tunnel and Shopify admin setup
- [Architecture](docs/architecture.md): sign-in flow, folder layout, how the frontend is served, and search performance
- [Production runbook](docs/deploy/runbook.md)
- Design notes: [AI assistant](docs/designs/ai-assistant.md), [analytics](docs/designs/analytics.md), [billing](docs/designs/billing.md), [settings](docs/designs/settings.md)
