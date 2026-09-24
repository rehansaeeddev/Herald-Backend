# Herald backend — production runbook

Everything an operator must set and keep running for Herald to work in
production. If something here is wrong, the "what breaks" column tells you how it
shows up.

Herald is the Laravel backend that serves the React SPA and talks to Shopify and
the WhatsApp Cloud API. Dev runs on SQLite + the `sync` queue + an ngrok tunnel;
**production is different on every line below.**

---

## 1. Environment variables

Only the variables that matter in production are listed. Anything not here uses
its framework default. **Secrets** (marked 🔒) must come from a secret store, not
a committed file, and never appear in logs.

### App core

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `APP_ENV` | `production` in prod. Gates dev-only tooling (e.g. `herald:dev-approve-templates` refuses unless `local`/`development`). | Wrong value can expose dev shortcuts, or disable prod optimisations. |
| `APP_KEY` 🔒 | Encryption key for the app. Encrypts the stored Shopify + WhatsApp tokens. | Missing → app won't boot. **Changed after go-live → every stored token becomes undecryptable; all shops must reconnect.** Set once, back it up. |
| `APP_DEBUG` | Must be `false` in prod. | `true` leaks stack traces + config to users. |
| `APP_URL` | The public HTTPS origin (e.g. `https://app.herald.example`). Used to build absolute URLs and the embedded shell. | Wrong → broken OAuth redirects, media/asset URLs, "refused to connect" in the Shopify frame. |

### Database (MySQL in prod)

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `DB_CONNECTION` | `mysql` in prod (SQLite is dev-only). | Wrong driver → no data, or boot failure. |
| `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` 🔒 | MySQL connection. | Wrong → app can't read/write anything: no inbox, no webhooks stored, everything 500s. |

### Queue, cache, Redis

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `QUEUE_CONNECTION` | `redis` (or `database`) in prod — **never `sync`**. Webhooks, sends and media archiving run as queued jobs. | `sync` → every webhook processes inside the HTTP request: slow, and Meta/Shopify retries pile up. No worker → **jobs never run** (see §2). |
| `CACHE_STORE` | `redis` in prod. | Falls back to slower store; fine but not ideal. |
| `REDIS_HOST` / `REDIS_PORT` / `REDIS_PASSWORD` 🔒 | Redis for queue + cache. | Queue/cache unavailable → jobs don't run, sends stall. |

### Filesystem / WhatsApp media  ⚠️ read this one

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| **`WHATSAPP_MEDIA_DISK`** | Disk that inbound WhatsApp media is archived to. **MUST be `s3` in production.** | **If left as `local`, archived media lives on the app server's disk and is LOST on every redeploy/scale event** — item 53 archives media on receipt precisely so it survives Meta's ~30-day retention; a local disk throws that away. |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` 🔒 / `AWS_DEFAULT_REGION` / `AWS_BUCKET` | The S3 bucket for media (and any other cloud storage). | Missing with `WHATSAPP_MEDIA_DISK=s3` → media archiving + the inbox media proxy fail (thread shows "no longer available"). |
| `WHATSAPP_MEDIA_RETENTION_DAYS` | How long archived media is kept before `whatsapp:prune-media` deletes it (default 90). | Too low → media disappears sooner than expected; too high → unbounded storage growth. |
| `WHATSAPP_MAX_MEDIA_BYTES` | Hard cap on a media download (default 100 MB, Meta's max). | Too low → large media never archives (marked unavailable). |

### Shopify

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `SHOPIFY_API_KEY` / `SHOPIFY_API_SECRET` 🔒 | App credentials. Verify session tokens + webhook HMAC, do token exchange. | Wrong → **no shop can authenticate**; all API calls 401, all webhooks rejected. |
| `SHOPIFY_API_VERSION` | Admin API version. Must match `shopify.app.toml` (a test guards this). | Drift → webhook/GraphQL calls fail on removed fields. |
| `SHOPIFY_SCOPES` | Requested scopes. | Mismatch with the Partner dashboard → reinstall loops. |

### WhatsApp / Meta

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `WHATSAPP_APP_ID` / `WHATSAPP_APP_SECRET` 🔒 | Meta app credentials for Embedded Signup + token exchange/refresh. | Wrong → merchants can't connect WhatsApp; token refresh fails → sends stop after ~60 days. |
| `META_CONFIG_ID` | Facebook Login for Business config id for the Embedded Signup popup. Public-safe (runs client-side). | Missing → the "Connect WhatsApp" popup won't start. |
| `WHATSAPP_VERIFY_TOKEN` 🔒 | Verifies Meta's webhook subscription (the GET challenge). | Must match what's set in the Meta dashboard, or **Meta won't deliver any WhatsApp webhooks** (no inbound messages, no delivery statuses). |
| `WHATSAPP_GRAPH_VERSION` | Graph API version (e.g. `v26.0`). | Bump deliberately; a version Meta retired → API calls fail. |
| `WHATSAPP_MANUAL_CONNECT` | Dev/testing manual connect. **Keep `false`/unset in prod** — merchants must use Embedded Signup. | `true` in prod is a misconfiguration (webhooks follow the token owner). |

### AI (Phase 5)

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `AI_BASE_URL` / `AI_API_KEY` 🔒 / `AI_MODEL` | OpenAI-compatible endpoint (Groq now, self-host later). | Missing → AI features report "not configured" and stay hidden; nothing else breaks. |

### Billing

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `HERALD_BILLING_TEST` | Test charges flag. **Must be `false` in production.** | `true` in prod → charges are test-only; no real revenue. |

### Mail / logging (set for real alerts)

| Var | What it does | What breaks if missing/wrong |
|-----|--------------|------------------------------|
| `MAIL_MAILER` + provider vars 🔒 | Outbound mail (if used). | Misconfig → no email; not user-facing. |
| `LOG_CHANNEL` / `LOG_LEVEL` | Where logs go. Use a channel that ships somewhere durable in prod. | `single`/local → logs lost on redeploy; no incident trail. |

---

## 2. Long-running processes (must be running)

Herald does almost nothing synchronously — **without these two, the app looks up
but silently does nothing.**

### Queue worker — REQUIRED
```
php artisan queue:work --queue=default --tries=3
```
Runs the queued jobs. **If it's not running:**
- inbound WhatsApp webhooks (`ProcessWhatsAppWebhook`) never process → no inbound messages, no delivery statuses, no keyword opt-outs;
- media never archives (`ArchiveWhatsAppMedia`);
- contact enrichment + commerce ingest stop.

Run it under a supervisor (systemd / Supervisor / Horizon) so it restarts on
crash and on deploy.

### Scheduler — REQUIRED
```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```
Drives the cron jobs defined in `routes/console.php`. **If it's not running:**
- `herald:process-scheduled-sends` (every minute) never drains the send queue → **abandoned-cart, automation and campaign messages never go out**;
- `whatsapp:refresh-tokens` (daily) stops → tokens expire → sends fail after ~60 days;
- `whatsapp:sync-templates` / `webhooks:prune-rejections` / `contacts:prune-imports` / `whatsapp:prune-media` (daily) stop.

---

## 3. Webhooks to register

### Meta (WhatsApp) — in the Meta app dashboard
- Callback URL: `https://<APP_URL>/webhooks/whatsapp`
- Verify token: the value of `WHATSAPP_VERIFY_TOKEN`
- Subscribe the WhatsApp Business Account to the `messages` field (inbound
  messages + delivery statuses + template status updates).
- **Only one app can own the webhook for a number** — pointing this here stops
  any other app (e.g. the old Node server) from receiving them.

### Shopify — declared in `shopify.app.toml`, delivered by `shopify app deploy`
| Topic | Endpoint |
|-------|----------|
| `app/uninstalled` | `/webhooks/app/uninstalled` |
| `app/scopes_update` | `/webhooks/app/scopes_update` |
| `app_subscriptions/update` | `/webhooks/app_subscriptions/update` |
| `customers/data_request` | `/webhooks/customers/data_request` |
| `customers/redact` | `/webhooks/customers/redact` |
| `shop/redact` | `/webhooks/shop/redact` |
| `checkouts/create`, `checkouts/update` | `/webhooks/checkouts` |
| `orders/create`, `orders/paid`, `orders/updated` | `/webhooks/orders` |

The 3 GDPR topics (`customers/data_request`, `customers/redact`, `shop/redact`)
are **mandatory for App Store approval** and are also set in the Partner
dashboard. `customers/redact` + `shop/redact` erase customer data **and** their
cached media from the media disk (item 57).

---

## 4. Backups & restore

**What holds state:**
1. The **MySQL database** — every shop, token, conversation, message, order,
   automation, template, billing status. This is the source of truth.
2. The **media disk (S3)** — cached inbound WhatsApp media. Re-downloadable from
   Meta only within its ~30-day retention; after that, backups are the only copy.

**Back up:**
- MySQL: automated daily snapshots + point-in-time recovery (binlog) if the host
  supports it. Test a restore before launch.
- S3: enable bucket versioning + a lifecycle policy; cross-region replication for
  the media bucket if durability matters.
- **`APP_KEY`**: store it in the secret manager and back it up separately — a lost
  key makes every encrypted token in a DB backup useless.

**Restore drill:**
1. Restore the MySQL snapshot to the new DB, point `DB_*` at it.
2. Ensure the **same `APP_KEY`** is set (or tokens won't decrypt → shops must
   reconnect Shopify + WhatsApp).
3. Point `WHATSAPP_MEDIA_DISK`/`AWS_*` at the restored (or replicated) bucket.
4. Start the queue worker + scheduler (§2).
5. Smoke test: load the app in a dev store, open the inbox, send a test message,
   confirm a webhook round-trips.
