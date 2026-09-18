# Herald → Single Laravel Backend — Roadmap

Moving Herald onto one Laravel backend. Herald keeps only the UI.

**Legend:** `[x]` done · `[ ] 🟡` in progress · `[ ]` to do

## Progress

| Phase | Items | Done | Status |
|-------|-------|------|--------|
| 0. Decisions & setup | 4 | 4 | ✅ Done |
| 1. Shopify auth | 10 | 10 | ✅ Done |
| 2. WhatsApp core & inbox | 11 | 11 | ✅ Done |
| 3. Carts, orders, automations, campaigns | 10 | 10 | ✅ Done |
| 4. React frontend on Laravel | 6 | 3 | 🟡 In progress |
| 5. AI | 3 | 0 | ⬜ |
| 6. Switch over & launch | 8 | 1 | 🟡 In progress |
| **Total** | **52** | **39** | **0 in progress · 13 to do** |

---

## Phase 0 — Decisions & setup ✅

- [x] **1.** Decided on one Laravel backend; Herald keeps only the UI
- [x] **2.** Went through Herald's code (~14k lines, 14 database models)
- [x] **3.** Installed PHP 8.5 and Composer on the Mac
- [x] **4.** Created the Laravel 13 project and added `firebase/php-jwt`

## Phase 1 — Shopify auth ✅

- [x] **5.** Shopify settings in `config/shopify.php` and `.env`
- [x] **6.** `shops` table with encrypted tokens
- [x] **7.** Session token check on every API call
- [x] **8.** Installing new shops (token exchange) and refreshing tokens automatically
- [x] **9.** Admin GraphQL client for calling Shopify
- [x] **10.** Webhooks: uninstall, scopes update, and the 3 GDPR webhooks
- [x] **11.** Embedded page shell with the frame security header
- [x] **12.** 56 tests passing, both in the workspace and on the Mac
- [x] **13.** Test inside the real Shopify admin — verified on oveelab.myshopify.com (session-token auth + token exchange work end to end)
- [x] **14.** `git init` + first commit; stopped tests writing to `storage/logs/laravel.log`

## Phase 2 — WhatsApp core & inbox ✅

- [x] **15.** Tables: WhatsApp connection, contacts, conversations, messages, templates, activity log — migrations, models, factories, tests (verified on SQLite + MySQL)
- [x] **16.** WhatsApp Cloud API client: send text/template/media messages, mark read, upload & download media — client, typed exceptions, test-creds command, tests
- [x] **17.** Connecting WhatsApp: Meta embedded signup, manual connect, refresh the 60-day token, disconnect — Connector, API endpoints, onboarding lifecycle, daily refresh command, tests
- [x] **18.** Meta webhook (`/webhooks/whatsapp`): signature check, incoming messages, delivery statuses — GET challenge, HMAC middleware (fail-closed), queued processor (routing, inbound, forward-only statuses), tests
- [x] **19.** Inbox: conversation list & threads, start, reply, send media, mark read, resolve, opt-in, the 24-hour reply window
  - [x] **19a.** Read: list + threads (cursor pagination, filters, shop-scoped)
  - [x] **19b.** Write: start, reply, media, mark read, resolve, opt-in, 24-hour window + consent, idempotency
- [x] **20.** Media proxy endpoint — shop-scoped, disk-cached, streamed
- [x] **21.** Customer search through Shopify, and filling in contact details from Shopify — search endpoint + EnrichContact job (best-effort, PCD-graceful)
- [x] **22.** Templates: sync with Meta, create/edit/delete, drafts, submit for review, test send
  - [x] **22a.** Sync & read: WABA-scoped Meta sync (paging, cross-shop upsert, prune), `components` column, `TemplateStatus` enum, list/show endpoints, `whatsapp:sync-templates` command, `message_template_status_update` webhook
  - [x] **22b.** Write & test-send: create/edit/delete, local drafts, submit for review, test send (positional-variable conversion, param validation, shared-delete warning)
- [x] **23.** Contacts: list & stats, CSV import, consent updates
  - [x] **23a.** List, stats, bulk consent — DB-side list (filter/search/whitelisted sort + `id` tie-breaker, pagination), stats endpoint, bulk consent (subscribe needs `confirm_consent`), audit event
  - [x] **23b.** CSV import — queued job + per-row report, dedup by (shop, wa_id), tag merge, consent gating (`none`→`subscribed` only, with confirmation), one running import per shop, BOM/`;`/non-UTF-8 handling
- [x] **24.** Real handling for the GDPR customer webhooks, now that customer data is stored — customers/redact (match by shopify_customer_id/email/phone→wa_id, hard-delete + cascade), customers/data_request (+ `GET /contacts/{id}/export`), shop/redact sweeps import files; audit events + logs are ids-only; import reports mask phones and are pruned after 30 days
- [x] **25.** STOP/UNSUBSCRIBE keywords: auto-opt-out on inbound STOP/UNSUBSCRIBE (and opt back in with START), from the Meta webhook — `ConsentKeywords` service (exact match, incl. button/interactive replies), keyword-sourced consent + ids-only audit, one-time confirmation (lang file, only on an actual change)

## Phase 3 — Carts, orders, automations, campaigns ✅

- [x] **26.** Tables: checkouts, orders, automations and their steps, segments, campaigns — migrations, models, factories, schema test; the send queue is `scheduled_sends` (dedupe-unique per shop, `is_marketing`, contact/message FKs, `claimed_at`). GDPR: `customers/redact` (item 24) must also delete that customer's orders and cancel their pending sends — `shopify_customer_id` is on checkouts/orders for that; wiring lands with the order handling
- [x] **27.** Webhooks: `checkouts/create` & `checkouts/update`; `orders/create`, `orders/paid`, `orders/updated` — queued ingest (CommerceIngest), string→minor-unit money (0/2/3-decimal), out-of-order skip via `shopify_updated_at`, checkout→order recovered-flip (id + token), COD detection, PCD-safe (empty customer fields OK); extended `customers/redact` to delete the customer's checkouts + orders
- [x] **28.** One-time import of existing carts and orders from Shopify — `BackfillCommerce` job pulls recent orders + abandoned checkouts via Admin GraphQL (cursor pagination, capped 5 pages each), maps nodes into webhook-shaped arrays (GID stripped, string money, `updatedAt` for staleness) and reuses `CommerceIngest` upserts (idempotent, stale-safe); recovery enqueue suppressed on import; graceful on GraphQL/PCD errors. Trigger: `POST /commerce/backfill` + `herald:backfill-commerce` command
- [x] **29.** Abandoned cart recovery, both manual and automatic — `RecoveryScheduler` enqueues `scheduled_sends` from active cart_abandoned automations on abandon (dedupe, delay, is_marketing by category) + cancels on recovery (both checkout_id/token); manual `POST /checkouts/{id}/recover` sends a template now via the Inbox (consent-gated), stamps contacted_at, cancels pending. The queue DRAIN that fires the automatic sends is item 34.
- [x] **30.** Cash-on-delivery (COD) confirmation flow: send the message and handle the reply — `POST /orders/{id}/cod/confirm` sends a template (consent-gated) + sets cod_status=pending; `CodKeywords` (off the inbound webhook) flips the newest pending COD order confirmed/declined on YES/NO (decline wins ties), ids-only audit, one-time ack (`whatsapp.cod_autoreply`). Shared `HandlesInboundKeywords` trait with item 25.
- [x] **31.** Automations: create, configure, turn on/off, and send automatically when triggered — CRUD + configure + on/off + steps (replace-all in a transaction); `AutomationScheduler` fires `order_placed`/`order_fulfilled` off the order ingest into `scheduled_sends` (step expansion, cumulative delays, dedupe `order:{id}:auto:{id}:{pos}`, `is_marketing` by category, marketing needs a subscribed contact, suppressed on backfill, cancelled order cancels pending); activate guards (`trigger_not_supported` for order_delivered/back_in_stock/tagged_vip — no webhook/data — plus `not_configured`, `template_not_approved`). cart_abandoned stays on item 29
- [x] **32.** Segments: create, delete, work out which contacts belong to each — CRUD (`SegmentController`: index/store/show/members/destroy, shop-scoped) + `SegmentMembers::query(Shop, ?Segment): Builder` — the shared contract campaigns use — returning the shop's subscribed contacts matching `criteria` (`min_orders`/`min_spend_cents`/`tag` via `whereJsonContains`; null segment = all subscribed), `cached_count` recomputed on read; system segments can't be deleted (422)
- [x] **33.** Campaigns: create, send now, schedule — a contact opt-out (item 25) must cancel that contact's pending/scheduled marketing sends (campaigns + automations) — `CampaignController` (index/store/show/send/schedule/cancel/destroy, shop-scoped); sending dispatches `EnqueueCampaignSends` (queued, chunked) which writes one `scheduled_sends` row per `SegmentMembers` recipient (dedupe `campaign:{id}:{contact}`, is_marketing=true, `run_at` now/scheduled_at, `expires_at`), drained by item 34's worker — never sends directly; only approved templates (422 template_not_approved); sent/delivered/replied counts computed live from linked messages. Opt-out cancellation is handled by item 34's `ConsentKeywords`→`SendQueue::cancelPendingMarketing`
  - [x] **33b.** Campaign hardening — cancel race (job + worker stop on a cancelled campaign, `campaign_cancelled`); state guards (send/schedule from draft/scheduled only, `campaign_not_draft`; reschedule moves pending rows in place; send-now brings scheduled rows forward); status lifecycle (worker flips scheduled→sending→sent, empty segment finishes in the job); `template_language` column (saved + used, no more en_US fallback); block templates needing `{{vars}}`/media (`template_needs_variables`); retry only rate limits + transient errors, permanent Meta errors fail at once with the code saved (`scheduled_sends.error_code`); delete draft **and** cancelled; speed (chunked `insertOrIgnore`, `index()` skips per-row counts)
- [x] **34.** Laravel queue & scheduler to replace the Node poller, so no message goes out twice — `SendQueue` (drained every minute by `herald:process-scheduled-sends`) claims due rows safely (row lock + `claimed_at`, 15-min stale reclaim, batches of 25 up to ~50s) and sends through the Inbox; stable `last_error` codes (`expired`/`cart_recovered`/`consent_withdrawn`/`reauth_required`/`not_connected`/`quiet_hours`/`ambiguous_timeout`/`send_failed`); `client_message_id ss:{id}:{attempts}` idempotency (no double-send after a stale reclaim); backoff 5/15/45 then failed, a timeout never retried; success stamps `message_id`, checkout `contacted_at`, automation counters; opt-out cancels pending marketing; new nullable `expires_at` (run_at + 24h). Scheduler `withoutOverlapping(10)->onOneServer()`
  - Right before each send, re-check the cart status (still open/not recovered), the contact's consent, and the connection status — don't send on stale state
  - Respect quiet hours by POSTPONING sends (reschedule `run_at`), never dropping them
- [x] **35.** Data for the dashboard and activity feed — `GET /dashboard/metrics?from&to` (range-filtered, grouped SQL): conversations+unread, contacts by consent, carts recovered + recovery revenue, COD pending/confirmed/declined, messages sent/delivered/read/failed; `GET /activity?cursor&category` — cursor-paginated activity feed, category-filtered, ids-only (no PII). Bad range/category → `{code,message,field}` 422

## Phase 4 — React frontend on Laravel 🟡

- [x] **36.** Move the UI into a React app (Vite) that Laravel serves — React 19 + React Router 7 + TypeScript, living in the separate **Herald** repo (not `resources/js`). Laravel serves the Vite build from `public/frontend` via its manifest and mounts it in the embedded shell; Polaris web components + App Bridge from the CDN (no `@shopify/polaris` — front-runs item 39). `/` → `/app` redirect keeps the whole query string; `/app/{path?}` catch-all serves the shell for deep links. `AppLayout` renders `<ui-nav-menu>` with click-interception → React Router (href kept for middle/ctrl-click, first item is `rel=home`); the nav **grows one link per page** as pages are ported — never a live link to an unbuilt page. NotFound catch-all + top-level ErrorBoundary + JSX typings for `<s-*>`/`<ui-*>`. Setup Wizard off the nav (Dashboard links it). Repo split + serving contract in 36b
- [x] **36b.** Repo split + serving contract (the move) — foundational; recorded here because it otherwise lives only in chat:
  - **Locked rule:** `Herald` = frontend source only; `herald backend laravel` = backend only. No frontend source in the backend repo, no backend code in the frontend repo.
  - **Build contract:** the frontend Vite-builds to `dist/` (manifest + hashed assets); a copy script (`scripts/copy-build.mjs`, run from a Vite `closeBundle` plugin) copies `dist` into the backend's `public/frontend` and writes `build-info.json` (the frontend short SHA). Copy destination overridable via `HERALD_BACKEND_PUBLIC`; the backend read path is `config('herald.frontend_path')` (default `public/frontend`). `public/frontend` is gitignored in the backend. The shell reads `public/frontend/manifest.json`, returns **503** if the build is missing, sends the shell HTML `no-store`, and stamps **both** SHAs (frontend from build-info.json, backend from its own commit) as meta tags.
  - **Why `/frontend`, not `/app`:** a `public/app` directory shadows the `/app` route (`php artisan serve` and nginx `try_files $uri` both match an existing path first), so bare `/app` would 404/403 instead of serving the shell. Assets live at `/frontend/*`; `/app` + `/app/*` stay pure Laravel routes.
  - **Same-origin is non-negotiable:** App Bridge injects the Shopify session token only on same-origin fetches, so Laravel serves the built files itself — never a separate domain/CDN.
  - **Port reference:** the last Node/Remix commit is tagged `port-base-f77cff6` (both repos); before-shots of the old pages live in `Herald/docs/before/`
- [x] **37.** Shared helper for calling the Laravel API — `app/lib/api.ts` fetch wrapper over `/api/herald/*` (relative URL so App Bridge injects the session token) + TanStack Query as the caching layer. Typed `ApiError` with reauth/session-loss keyed on **code, not status** (409 is `reauth_required` OR `number_taken`); 401 retried once then `session_lost`, 429 retried once within a 30s cap (Retry-After as seconds/HTTP-date or JSON `retry_after`), 204/empty → void, non-JSON error bodies → generic error with the status, ~30s timeout (distinct `timeout` code, never a retry trigger), caller aborts propagate untouched. `newIdempotencyKey()` (`client_message_id`, created once per action, reused on retry) + `api.paginate` (stops on a repeated cursor, caps pages). Reconnect banner + one-time reload (guard cleared on the first success); query defaults no-retry-on-4xx / mutations no-retry / focus-refetch with a 30s stale window. 20 Vitest tests. (Lives in the Herald repo.)
- [ ] **38.** Port the 11 active pages: Dashboard, Connection, Inbox, Contacts, Carts & orders, Automations (with the builder), Campaigns, Segments, Templates (with the editor), Settings, Setup wizard. **Nav rule:** the menu shows a page's link only once that page is ported and works — each page adds its own nav link as part of its own work; never a live link into an unbuilt/empty page (App Store review flags empty pages). Port order: Connection → Inbox → Dashboard → Templates → Segments → Contacts → Campaigns → Automations (+builder) → Templates editor; Carts & orders + Settings last (need new backend endpoints). Gate per page: written parity checklist vs `git show port-base-f77cff6:<route>` + harness after-shot; before-shots in `docs/before/`
  - **Ported so far:** Connection, Inbox, Dashboard. Dashboard added backend endpoints with **real** values (no hardcoded "Active"/"0 backlog"): `GET /dashboard/overview` (greeting in the shop's timezone, connection state, top automations by sends *this week*) and `GET /dashboard/health` (5 rows from stored signals — Meta status + last check, webhook delivery/rejection, send-queue age of oldest due row, template drafts, token expiry), plus `messages.inbound` + `conversations.open` on `/dashboard/metrics`. Webhook signals: `shops.last_webhook_received_at`/`last_webhook_topic` + a throttled `webhook_rejections` log (48h prune via `webhooks:prune-rejections`), stamped in `VerifyShopifyWebhook`; `whatsapp_connections.last_health_checked_at` stamped by the daily token refresh. Registration-check dropped — declarative (shopify.app.toml) webhooks aren't returned by the Admin `webhookSubscriptions` query, so it could only ever read "all missing". "Send test message" opens a real send modal (`/whatsapp/test-message`), not the original's fake "queued" toast.
  - **Activity page** (off-nav, reached from the Dashboard's "View all"): built against the live `/activity` endpoint — cursor pagination + single-category server-side filter; route `/app/activity` added (deliberately **not** in the sidebar nav). **The Dashboard's "View all" link is restored.** The original's fake "Export" toast and client-side free-text search were dropped (no export endpoint exists; a text search would only cover already-loaded rows, never the whole log). If a real Export or full-text search is wanted later, that's a fresh item.
  - **Templates — DONE (list + editor).** Backend guard: deleting a template that automations/campaigns still send returns 409 `template_delete_confirm` with EVERY reason at once (`warnings:[{template_in_use, used_by}, {template_shared, shops}]`, confirm-to-override); on a confirmed delete the references are detached — referencing automations paused, queued `scheduled_sends` cancelled, an activity event logged. `TemplateResource.used_by` powers the list's "Used in" + delete warning. List: tabs+counts, client-side filter/sort/search, bulk delete, honest empty states (no fake catalog). Editor: full builder + WhatsApp phone preview + inline Meta-rule validation + example values + buttons; single-delete uses the two-stage warnings flow; editing an approved template warns it resubmits. `ApiError` now carries the parsed `body` (for `warnings`).
  - **Header data-loss FIXED (was silent).** Editing a synced template with a header used to strip it: `buildComponents($input)` rebuilds BODY/FOOTER/BUTTONS from the editor payload, which has no header field, and `saveDraft`/`submit` resubmitted without it. Now `buildComponents` takes a `?header` and both callers pass the existing template's HEADER through, so an edit keeps it (test: `test_editing_a_synced_template_keeps_its_existing_header`). Editor shows an existing header read-only ("Image header — managed in WhatsApp Manager"); "Save draft" is hidden on non-drafts (the update path is drafts-only).
  - **[ ] Roadmap — header authoring (before launch).** Image headers are standard for marketing templates; their absence is a visible gap vs competitors. Scope: backend (accept a `header` in `validateTemplate`, build the HEADER component in `buildComponents`, submit it to Meta, handle sample-media upload for image/video/document) + the editor control (format select + text/media input) + render the header in the phone preview. Until then headers are preserved-but-read-only (above).
  - **Segments + Contacts — DONE.** Segments: currency-aware spend (backend Money helper, not a flat ×100) + delete warns which scheduled campaigns would broaden to all-subscribed (`used_by_campaigns`). Contacts: server-side load-more list, min-3 search, `country` derived from the E.164 number (`PhoneNumber::region`, computed — no column; not sortable), bulk consent with an opt-in attestation on subscribe, real queued CSV import (poll + per-row report, import id persisted in localStorage so it survives a reload), per-contact GDPR export. Shared `lib/money.ts` on the frontend mirrors the backend decimals rule (Intl's CLDR digits render PKR/INR at 0 and can't be trusted).
  - **[ ] Roadmap — Export all contacts (streamed CSV) (before launch).** Merchants ask for it, usually when leaving or backing up. The per-contact GDPR export already covers the legal obligation; this is convenience. Scope: a backend endpoint that streams every contact as CSV (chunked, no full load into memory) + a frontend "Export all" action.
  - **Tech debt (templates referenced by name, not id).** Campaigns (`campaigns.template_name`), automations (`automation_steps.template_name` + `automations.config.templateName`) and `scheduled_sends.template_name` all point at a template by its **name string**. That's why the in-use guard has to be computed by name in three places, and it silently drifts if a template is deleted and recreated in Meta (same name, new identity — or a renamed template orphans its references). Real fix: reference by template id (or `name`+`language` with a proper FK/index) and migrate the existing string columns. Not now — recorded so it isn't rediscovered.
- [ ] **39.** Swap Polaris React (retired by Shopify) for Polaris web components
- [ ] **40.** One command that starts Laravel, Vite and the tunnel together

## Phase 5 — AI ⬜

- [ ] **41.** AI service at `/api/ai/*`, using Groq for now and a self-hosted model later
- [ ] **42.** Chatbot settings, suggested replies in the Inbox, and handing chats to a person when the bot can't answer
- [ ] **43.** Turn the AI Chatbot page back on

## Phase 6 — Switch over & launch ⬜

- [ ] **44.** Point `shopify.app.toml` at the Laravel server and run `shopify app deploy`
- [ ] **45.** Delete the Node server code from Herald (`app/lib`, `prisma`, `shopify.server.ts`, webhook routes)
- [ ] **46.** Production setup: MySQL, Redis queue, HTTPS hosting, backups, monitoring
- [ ] **47.** Fix the API version in the toml: `2026-10` isn't a stable release until 1 October
- [ ] **48.** Get Shopify's approval for Protected Customer Data (needed to read customer phone numbers)
- [ ] **49.** Billing, using Shopify's Billing API
- [x] **50.** Hidden-page decisions (2026-09-18) — which of the old app's off-nav pages carry over: **AI Chatbot** → kept, Phase 5 (item 43); **Analytics** → kept, Phase 6 (turn on alongside Billing); **Billing** → kept, Phase 6 (item 49, required for launch); **Team** → **dropped**, not returning; **Integrations** → **dropped**, not returning. Per the item-38 nav rule none appear in the nav until built. Before-shots kept as reference: `docs/before/later/` (Chatbot, Analytics, Billing), `docs/before/dropped/` (Team, Integrations)
- [ ] **51.** Submit to the App Store
