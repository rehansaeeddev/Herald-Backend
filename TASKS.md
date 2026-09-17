# Herald → Single Laravel Backend — Roadmap

Moving Herald onto one Laravel backend. Herald keeps only the UI.

**Legend:** `[x]` done · `[ ] 🟡` in progress · `[ ]` to do

## Progress

| Phase | Items | Done | Status |
|-------|-------|------|--------|
| 0. Decisions & setup | 4 | 4 | ✅ Done |
| 1. Shopify auth | 10 | 10 | ✅ Done |
| 2. WhatsApp core & inbox | 10 | 8 | 🟡 In progress |
| 3. Carts, orders, automations, campaigns | 10 | 0 | ⬜ |
| 4. React frontend on Laravel | 5 | 0 | ⬜ |
| 5. AI | 3 | 0 | ⬜ |
| 6. Switch over & launch | 8 | 0 | ⬜ |
| **Total** | **50** | **22** | **0 in progress · 28 to do** |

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

## Phase 2 — WhatsApp core & inbox ⬜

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
- [ ] **23.** Contacts: list & stats, CSV import, consent updates
- [ ] **24.** Real handling for the GDPR customer webhooks, now that customer data is stored

## Phase 3 — Carts, orders, automations, campaigns ⬜

- [ ] **25.** Tables: checkouts, orders, automations and their steps, segments, campaigns
- [ ] **26.** Webhooks: `checkouts/create` & `checkouts/update`; `orders/create`, `orders/paid`, `orders/updated`
- [ ] **27.** One-time import of existing carts and orders from Shopify
- [ ] **28.** Abandoned cart recovery, both manual and automatic
- [ ] **29.** Cash-on-delivery (COD) confirmation flow: send the message and handle the reply
- [ ] **30.** Automations: create, configure, turn on/off, and send automatically when triggered
- [ ] **31.** Segments: create, delete, work out which contacts belong to each
- [ ] **32.** Campaigns: create, send now, schedule
- [ ] **33.** Laravel queue & scheduler to replace the Node poller, so no message goes out twice
- [ ] **34.** Data for the dashboard and activity feed

## Phase 4 — React frontend on Laravel ⬜

- [ ] **35.** Move the UI into a React app (Vite) that Laravel serves
- [ ] **36.** Shared helper for calling the Laravel API
- [ ] **37.** Port the 11 active pages: Dashboard, Connection, Inbox, Contacts, Carts & orders, Automations (with the builder), Campaigns, Segments, Templates (with the editor), Settings, Setup wizard
- [ ] **38.** Swap Polaris React (retired by Shopify) for Polaris web components
- [ ] **39.** One command that starts Laravel, Vite and the tunnel together

## Phase 5 — AI ⬜

- [ ] **40.** AI service at `/api/ai/*`, using Groq for now and a self-hosted model later
- [ ] **41.** Chatbot settings, suggested replies in the Inbox, and handing chats to a person when the bot can't answer
- [ ] **42.** Turn the AI Chatbot page back on

## Phase 6 — Switch over & launch ⬜

- [ ] **43.** Point `shopify.app.toml` at the Laravel server and run `shopify app deploy`
- [ ] **44.** Delete the Node server code from Herald (`app/lib`, `prisma`, `shopify.server.ts`, webhook routes)
- [ ] **45.** Production setup: MySQL, Redis queue, HTTPS hosting, backups, monitoring
- [ ] **46.** Fix the API version in the toml: `2026-10` isn't a stable release until 1 October
- [ ] **47.** Get Shopify's approval for Protected Customer Data (needed to read customer phone numbers)
- [ ] **48.** Billing, using Shopify's Billing API
- [ ] **49.** Decide what to do with the hidden pages: Analytics, Team, Integrations
- [ ] **50.** Submit to the App Store
