# Dummy-data inventory — port audit

**Rule:** nothing from the old app gets ported as a number unless we can name where it
comes from. The Node reference (`port-base-f77cff6`) is padded with dummy data dressed
as real. Before porting a page, every number / list / badge / card / button is classified,
and every DUMMY/DEAD item is either **made real** (name the backend it needs) or **dropped**
(honest empty state or "—" with a reason — never a fake value).

**Legend**
- **REAL** — derived from real data; the source (endpoint / table / column) is named.
- **DUMMY** — hardcoded, seeded, mocked, or a constant / never-written column.
- **DEAD** — a control that does nothing, or whose change is not persisted.

**Sources:** Node = files at `port-base-f77cff6` in the `Herald` repo. Laravel = current
`herald backend laravel`. Line cites are `file:line` from those revisions.

**Provenance of the fake numbers.** They are not code literals — they are seeded DB rows
written by the reference app's demo seeder `seed-demo.mjs`. A text search for `68391` or
`14600` finds nothing in the source. The seeded per-row automation values (what a demo
store shows) were: Abandoned cart recovery 14,600 / 84% / 31% / $56,141 · COD confirmation
2,322 / 95% / 89% · Order confirmation 7,654 / 96% / 40% · Shipping update 6,944 / 97% /
63% · Review request 1,478 / 90% / 24% / $12,250 · Win-back offer —. (Flag: no `61%`
read-rate literal exists; the only 24% is Review request's *click* rate — the brief's
"read 61% / click 24%" was a paraphrase, not a source value.)

---

## Locked decisions (this session)

These are the final calls; they supersede any "make real OR drop" wording in the tables below.

**Automations**
- **Sent** — keep (real, `sends_count`, written by `SendQueue`).
- **Delivered % + Read %** — **make REAL.** A new `AutomationStats` service joins
  `scheduled_sends` (`kind='automation_send'`, grouped by `automation_id`) → `messages`,
  exactly like `CampaignStats`. Show the **counts beside the rate** ("3 of 3 read") so small
  numbers don't read as a triumphant 100%. Funnel semantics: Delivered% = delivered÷sent,
  Read% = read÷delivered.
- **Clicked** — **drop** (no link tracking; a separate feature).
- **Revenue + Orders influenced** — **drop**, folded into ONE roadmap item:
  *Revenue attribution (orders → campaign/automation sends)* — campaigns and automations
  get it together. Nothing writes `campaigns.revenue_cents` or `automations.revenue_cents`;
  until attribution exists, revenue is absent from both pages (not shown as 0).
- **Recommended cards** — **drop** (they create drafts that can never activate).
- **Triggers** — the create modal and builder offer only the three the backend fires
  (`cart_abandoned`, `order_placed`, `order_fulfilled`). An existing automation on an
  unsupported trigger shows **"Trigger not available yet"** (never "Paused"), and it must be
  **fixable**: in the builder the merchant can switch it to a supported trigger (then
  activate) or delete it — the message says what they can do.
- **Builder** — rebuild on the real endpoints (`store` / `update`+`syncSteps` / `activate` /
  `pause`), showing only fields that have columns: name, trigger, and the step sequence
  (**template + delay only; no freeform body field** — the template is what's sent).
  Conditions, frequency cap, skip rules, discount: **not shown** (a later design item, not a
  port).
- **KPI band** — 3 real cards: Messages sent · Read rate · Running now.
- **Create flow** — keep the existing create MODAL (locked parity): name, trigger (three
  supported only), "Template to send (optional)" with "— choose later —"; a picked template
  becomes step 1; create draft → opens the builder route.

**Setup wizard**
- One `GET /api/herald/setup/status` → `{connected, automations_active, test_sent}`, from:
  `whatsapp_connections.status`; the active-automation count; and the existence of an
  `activity_events` row `meta->type='connection_test_send'`. **No new column** for these three.
- Step 2 is done when `automations_active > 0`. Its button takes the merchant to Automations
  (a one-click "enable recommended" is a later item — it needs matching approved templates first).
- **"Skip for now" is remembered** — add `shops.setup_dismissed_at`; the Dashboard banner
  respects it. When all three steps are done, the wizard stops being offered at all.

**Carts & orders** (later — the most backend to build)
- Build the read API with the **same cursor pagination** as the rest of the app.
- The recovery-rate caption is made **TRUE**, not reworded: recovery rate = recovered ÷
  abandoned carts **with a phone number** in the window (a cart with no phone can't be
  recovered over WhatsApp — that is the meaningful metric).
- **Drop the dead search bar** for now.

**Testing** — no jsdom stack; Node tests at the layers that break (see
`Herald/app/pages/inbox/templatePicker.test.ts`). Roadmap: *E2E smoke tests (Playwright
against the harness)* for inbox template send on a closed window + campaign send.

---

## 1. Campaigns — PORTED (de-dummied)

| Item | Node source | Class | Resolution in our port |
|---|---|---|---|
| KPI "Revenue from campaigns" | `campaigns.server.ts` `revenueCents = Σ c.revenueCents` — column never written | DUMMY | **Dropped** |
| KPI "Opt-out rate" | `optOutRate: 0` (`// not tracked → 0`) | DEAD | **Dropped** |
| KPI "Messages sent" / "Read rate" | stored `sentCount` / `deliveredCount` (seeded) | DUMMY | **Real** — `GET /campaigns/metrics` counts actual messages (30d), read/delivered |
| Per-row Recipients / Read / Clicked | `c.sentCount`, `deliveredCount/sentCount`, `repliedCount/sentCount` | DUMMY | **Real** — `CampaignStats` from linked messages; "Clicked"→"Replied"; on the detail page |
| Per-row Revenue | `c.revenueCents` | DUMMY | **Dropped** |
| Status badges, Create, Send | `c.status`, real mutations | REAL | Kept |

---

## 2. Dashboard — PORTED (de-dummied)

| Item | Node source | Class | Resolution in our port |
|---|---|---|---|
| "Top automations — N sends" | `app._index.tsx:93` `a.sendsCount` (seeded column) | DUMMY | **Real** — top automations by actual sends this week (`scheduled_sends`) |
| Health "Shopify webhooks: Active" | `app._index.tsx:96` hardcoded | DUMMY | **Real** — stored delivery/rejection signals |
| Health "Send queue: 0 backlog" | `app._index.tsx:97` hardcoded | DUMMY | **Real** — age of oldest due row |
| "Send test message" | `app._index.tsx:123` toast, no send | DEAD | **Real** — send modal (`/whatsapp/test-message`) |
| KPI tiles (messages/delivery/reply/open) | `db.message.count` 7d, `?? "—"` | REAL | Kept |
| Onboarding checklist (connected / automations live) | real connection + active count | REAL | Kept |

---

## 3. Automations + builder — TO PORT

### 3a. List page (`app.automations.tsx` + `automations.server.ts`)

| Item | Class | Evidence | Decision |
|---|---|---|---|
| KPI "Revenue from automations" | DUMMY | `server:81` sums `a.revenueCents`; column has **no writer** (Laravel `automations.revenue_cents` also never written; migration default only) | make real (needs: send→order attribution writing `revenue_cents`) **or drop** ("—", no attribution) |
| KPI "Messages sent" | REAL | `server:82` Σ `sendsCount`; Laravel `AutomationController:38` Σ `sends_count`, incremented by `SendQueue:247` on real `automation_send` | keep |
| KPI "Orders influenced" | DUMMY | `server:83 ordersInfluenced: 0` (`// not tracked yet`) | drop ("—") or make real (attribution) |
| KPI "Running now X of Y" | REAL | `server:77/84-85` status counts; Laravel `AutomationController:39-40` | keep |
| Per-row "Sent" | REAL | `server:70 sends: a.sendsCount` (write-backed; 0 → "—") | keep |
| Per-row "Read" | DUMMY | `server:71` reads `cfg.readRate` from `config` JSON — present only in **seeded demo data** (`server:62-63`); no Laravel column at all | make real (Meta status webhooks → per-automation `read_rate`) **or drop** ("—") |
| Per-row "Clicked" | DUMMY | `server:72` `cfg.clickRate`, same seeded config; no Laravel column | make real (click tracking → `click_rate`) **or drop** ("—") |
| Per-row "Revenue" | DUMMY | `server:73 a.revenueCents`, never written | make real (attribution) **or drop** ("—") |
| Row name / description / status badge | REAL | `server:68-69` from `trigger`, `_count.steps`, `status` | keep |
| On/Off/Set-up toggle | REAL | persists `status` (`server:96`; Laravel activate/pause) | keep |
| Create modal (Name/Trigger/Template/Delay) | REAL | persists to `automations` + `config` (`server:117-126`) | keep |
| Configure modal (Template/Delay) | REAL | persists `config` (`server:138-142`) | keep |
| "Recommended: Browse abandonment" card | DEAD | `tsx:272` → `RECIPES[3]` trigger `back_in_stock` — **UNSUPPORTED** (`Automation.php:31`); "Set up" writes a draft that can never activate (`trigger_not_supported`) | **drop** (or make real: wire a `back_in_stock` source first) |
| "Recommended: Welcome message" card | DEAD | `tsx:276` → `RECIPES[4]` trigger `tagged_vip` — **UNSUPPORTED** (`Automation.php:32`) | **drop** (or make real: customer-tag webhook first) |

### 3b. Builder route (`app.automations.builder.tsx`) — persists NOTHING

The route's loader only authenticates and returns `null`; there is **no `action`** in the
file (`builder.tsx:65-68`). Every field is local `useState`; every button fires a toast.
**All builder controls are DEAD.** Highlights:

| Control | Class | Note |
|---|---|---|
| Activate / Save draft / Test send / Duplicate | DEAD | toasts only (`builder.tsx:154-168`) |
| Name / Trigger / First-delay | DEAD | state only; trigger *would* map to `automations.trigger` but no save |
| Conditions + "Add condition" | DEAD/DUMMY | only re-adds hardcoded `cart_value_gt_50`; **no schema column** |
| Message steps: Template / Delay / Body | DEAD | columns exist (`automation_steps.template_name/delay_minutes/body`, saved by `AutomationController::syncSteps`) but this builder never calls it |
| Recipients / Segment / "Skip customers who" | DEAD | **no columns** for audience/segment/skip |
| Frequency cap "Max 2 / week" | DUMMY | hardcoded literal badge |
| Discount On/Off + Code (`COMEBACK10`) | DEAD/DUMMY | no column |
| WhatsApp preview | DUMMY | hardcoded `"Ali"` / `"shop.link/c/8f3k"` substitutions (labelled sample) |

### 3c. Trigger-support matrix

| Trigger | Builder | Create modal | Backend fires it? |
|---|---|---|---|
| `cart_abandoned` | ✓ | ✓ | **YES** — RecoveryScheduler off checkout webhook |
| `order_placed` | ✓ | ✓ | **YES** — AutomationScheduler (`wasNew`) |
| `order_fulfilled` | ✓ | ✓ | **YES** — AutomationScheduler (`becameFulfilled`) |
| `order_delivered` | ✓ | — | **NO** (`Automation.php:30` UNSUPPORTED) |
| `back_in_stock` | ✓ | ✓ | **NO** (`Automation.php:31`) |
| `tagged_vip` | ✓ | ✓ | **NO** (`Automation.php:32`) |

Supported = `cart_abandoned`, `order_placed`, `order_fulfilled`. The builder and create
modal offer triggers with no backend; both "Recommended" cards point at unsupported ones.

### 3d. Decisions
- **Keep real:** Messages sent, Running now, per-row Sent, name/description/status, On-Off toggle, Create/Configure modals.
- **Drop (→ "—" / removed):** Revenue KPI + per-row Revenue, Orders influenced, Read %, Clicked %, both Recommended cards, and the offer of unsupported triggers.
- **Rebuild honestly:** the builder — wire it to `AutomationController::store/update + syncSteps` for the fields that have columns (name, trigger, step template/delay/body); drop or spec-new-schema for conditions/recipients/segment/skip/frequency/discount (no columns, scheduler reads none of them).
- **Make real later (needs new backend):** automation revenue attribution (`revenue_cents` writer), read/click aggregation from Meta status webhooks, orders-influenced attribution.

---

## 4. Carts & orders — PORTED (de-dummied)

In the Node source almost everything here is **REAL** (fed by webhooks + the Shopify
backfill into `checkouts` / `orders`). The fakes are few; the real gap is that **Laravel
has no Carts-page read endpoint at all.**

### 4a. The fakes on the page

| Item | Class | Evidence | Decision |
|---|---|---|---|
| Recovery-rate caption "Of carts with a phone number" | DUMMY (caption lies) | `app.carts.tsx:278` static, but denominator is `recovered + open-with-phone` (`orders.server.ts:569`) | fix caption to match the real math |
| `recovered` / `recoveredOrderNumber` row fields | DUMMY | `orders.server.ts:453-454` constants, never rendered | drop |
| Search box + filters / clear / cancel | DEAD | `app.carts.tsx:295-307` all `() => undefined`, `filters={[]}`, `hideQueryField` | drop (or make real with server-side list filters) |
| "Missing phone" subtitle "Make phone required…" | static copy | `:288` guidance, not a data point | keep |

### 4b. The real numbers (all REAL in Node; **none sourced in Laravel yet**)

| Number | Node source | Laravel today |
|---|---|---|
| Recovered revenue | `orders.server.ts:566` Σ recovered `totalCents` (3-day window) | SQL exists at `DashboardController.php:200-204` but only on `/dashboard/metrics` |
| Recovery rate | `orders.server.ts:570` `recovered / (recovered + open-with-phone)` | **not computed anywhere** |
| COD confirmation rate | `orders.server.ts:576` `confirmed / total COD` | **not computed** (only grouped counts at `DashboardController.php:223-227`) |
| Missing-phone count | `orders.server.ts:568` open − with-phone | **not computed** |
| Abandoned / Orders / COD lists + tab counts | `checkouts`/`orders` tables (up to 100, client-paginated) | **no GET endpoint, no resource** |

Persisting actions already have Laravel equivalents: Sync (`POST /commerce/backfill`),
Message/again (`POST /checkouts/{checkout}/recover` → `contacted_at`), Request/Resend COD
(`POST /orders/{order}/cod/confirm` → `cod_status='pending'`).

### 4c. Backend built for this page
- `GET /commerce/checkouts?status=open` (recovered filter too), `GET /commerce/orders`,
  `GET /commerce/orders?cod=1` — `CommerceController@checkouts/orders`, cursor-paginated
  (like `/activity`), `CheckoutResource` / `OrderResource`.
- `GET /commerce/metrics` (`CartMetrics` service): recovered revenue + count, recovery
  rate, COD confirmation rate + waiting, missing-phone count, and the three tab counts.

### 4d. Resolution (what shipped)
- **Recovery rate — caption made TRUE.** `CartMetrics::forShop` computes it as
  recovered-with-phone ÷ (recovered-with-phone + open-with-phone), both sides restricted
  to carts carrying a WhatsApp number and to the 3-day window, so "Of carts with a phone
  number" is literally the math. **Recovered revenue** stays ALL recovered money in the
  window (not under-reported); its caption is a plain count ("N recovered · last 3 days"),
  not the original's base-mixing "X of Y carts" fraction. *(Judgment call flagged for
  review: the locked decision pinned only the RATE; leaving revenue unrestricted + dropping
  the fraction was the honest reading — easy to change if you'd rather the whole recovery
  card be phone-restricted.)*
- **Dropped:** the no-op search bar / filters, and the dead `recovered` / `recovered_order_id`
  row fields (never exposed by the resources).
- **Kept:** the "Missing phone" guidance copy; Sync / Message / Request-confirmation actions
  (existing endpoints). Tab counts come from the metrics bundle (lists are cursor-paginated),
  the same list/stats split Contacts uses.
- Nav: the sidebar link is still **held** (per your call on the Automations link) — the page
  is reachable at `/app/carts` and via the in-page "Automations" action, not yet in NAV_ITEMS.

---

## 5. Setup wizard — PORTED (de-dummied)

State is `done = [connected, automationsOn, testSent]` (`app.wizard.tsx:62-64`); the loader
returns only `{metaAppId, metaConfigId, connected, phone}` (`:39-43`).

| Item | Class | Evidence | Decision |
|---|---|---|---|
| Step 1 "Connect WhatsApp" ✓ | REAL | `:41` `connected: conn?.status === "connected"` ← `whatsapp_connections.status` (on `/whatsapp/connection`, `/dashboard/overview`) | keep (1:1) |
| Step 2 "Turn on automations" ✓ | DUMMY | `:58` `useState(false)`, flipped client-side only (`:98`), never server-backed | make real: `automations.active > 0` (already at `DashboardController:129`) |
| Step 2 "{n} enabled" count | DUMMY | length of hardcoded `DEFAULT_AUTOMATIONS = ["order_confirmation","shipping_update"]` (`:46`) | make real: active count |
| "Enable automations" button | DEAD | `:93-100` toast only | make real: `POST /automations` + `/activate`, or drop |
| Automation choice-list | DEAD | `:234` local state, sent nowhere | make real or drop |
| Step 3 "Send a test" ✓ | DUMMY (ephemeral) | send is real (`:108-111`) but `testSent` (`:60`) not persisted → resets on reload | make real: derive from `activity_events` `meta->type='connection_test_send'` (already written by `/whatsapp/test-message`) |
| Sample preview bubble | DUMMY | hardcoded `"…Demo Store. Order #1042 for PKR 3,890…"` (`:283`), labelled sample | keep (labelled) or drop |
| Progress bar / "{doneCount} of 3" | DUMMY (mixed) | `TASK_COUNT=3` (`:47`) over `[real, always-false, ephemeral]` | make real via the three real signals |
| "Skip for now" | DEAD | `:136-139` toast+nav, nothing recorded → re-nags every visit | make real (persisted skip flag) or drop |

### 5a. Backend built
`GET /api/herald/setup/status` (`SetupController@status`) → `{connected, automations_active,
test_sent, dismissed_at}` composed from: `whatsapp_connections.status`; the `automations`
active count; and the existence of an `activity_events` row `meta->type='connection_test_send'`
(no new column for the three signals). `POST /setup/dismiss` persists **`shops.setup_dismissed_at`**
(the one new column) so "Skip for now" sticks.

### 5b. Resolution (what shipped)
- **Three real signals.** The wizard is a status guide off `/setup/status`; each step links to
  where the real action lives (Connect → Connection, Automations → Automations, Send-a-test →
  the Dashboard's real test-message modal, reused). The fake `automationsOn` toggle, the
  `DEFAULT_AUTOMATIONS` choice-list and the ephemeral `testSent` state are gone.
- **Step 2** = `automations_active > 0`; its button goes to Automations (a one-click "enable
  recommended" stays a later item — it needs matching approved templates first).
- **"Skip for now" remembered** (`/setup/dismiss` → `setup_dismissed_at`). The Dashboard's
  "Get Herald ready" nudge now hides when dismissed **or** all three are done, and gained the
  third "Send yourself a test" step; the header "Setup wizard" button hides once all done.
  *(Kept a low-key path back after a skip: the header button stays until all-done, so a skipped
  merchant isn't stranded — only the nag is silenced.)*
- **Dropped:** the hardcoded sample preview bubble (`…Demo Store. Order #1042 for PKR 3,890…`) —
  a labelled sample, but a fake-specific one the honest guide doesn't need.

---

## Net "make real" backend shopping list (for planning)

| Page | New backend needed | Or drop → merchant sees |
|---|---|---|
| Automations | revenue attribution (`revenue_cents` writer); read/click aggregation (Meta status webhooks → new columns); orders-influenced attribution; wire/rebuild the builder onto `store/update + syncSteps` | Revenue/Read/Clicked/Orders-influenced → "—"; builder trimmed to fields with columns; both Recommended cards removed; unsupported triggers hidden |
| Carts & orders | **DONE** — read API (checkouts/orders/COD lists, cursor-paginated) + `CartMetrics` bundle; `Order/CheckoutResource` | recovery-rate caption made true (phone-restricted, windowed); no-op search bar + dead row fields dropped |
| Setup wizard | **DONE** — `GET /setup/status` (3 real signals) + `POST /setup/dismiss` (`shops.setup_dismissed_at`) | wizard checkmarks compute honestly; enable-automations choice-list removed (→ link to Automations); skip persists; Dashboard nudge respects it |
