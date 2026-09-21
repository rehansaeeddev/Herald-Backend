# Session report — 2026-09-21 (autonomous run)

Built **Settings, Analytics and Billing** (fresh, not ports), tightened the
recovered-revenue currency, and added the requested nav links. Every piece
committed locally with tests green; **nothing pushed**. Stopped at AI Chatbot as
instructed (it isn't a page yet — no route, nothing to touch).

Final state: **backend 539 tests green, Pint clean across the app; frontend tsc
clean, 40 tests, `vite build` OK** (bundle copied to `public/frontend`).

## Commits

### Backend (`herald backend laravel`, branch `spa-serving`) — 9 this session
| Commit | What |
|---|---|
| `2a7a909` | style: pint (the 5 pre-existing test files) |
| `01bb385` | Carts: recovered revenue counts only shop-currency carts (+ test) |
| `cb0c74b` | design: Settings |
| `71b1deb` | Settings: messaging-policy read/save endpoints (+ tests, behaviour proofs) |
| `c8b00f1` | design: Analytics |
| `4e56222` | Analytics: daily time-series endpoint (+ index migration, tests incl. tz) |
| `ad59b9f` | design: Billing |
| `7ade5ba` | Billing: Shopify Billing API plumbing (plans from config) (+ tests, faked HTTP) |
| `d43ee26` | TASKS update |

### Frontend (`Herald`, branch `spa`) — 4 this session
| Commit | What |
|---|---|
| `e1be59a` | Settings: messaging-policy page |
| `c63f985` | Analytics: daily-trend page (range selector, cards, SVG chart) |
| `0e5e2fd` | Billing: plan + subscription page |
| `911a855` | Nav: Automations, Carts, Analytics, Settings, Billing (isolated commit) |

**Unpushed: backend 24, frontend 24** (both trees clean). Push yourself:
`git push` in each repo.

## Per-item outcome

1. **Pause behaviour** — already done last session (`146d624`). Verified: `pause()`
   cancels pending `automation_send` rows with `last_error='automation_paused'`;
   `errors.php` `send.automation_paused` = "Cancelled" / "You turned this automation
   off before this went out."; reactivation doesn't revive them. Test:
   `AutomationControllerTest::test_pausing_cancels_the_automations_pending_sends`.
   Nothing to change.
2. **Pint** — ran on the 5 flagged files, own commit `2a7a909`. Suite green.
3. **Recovered revenue currency** — both ingest paths already store `total_cents`
   in **shop** currency (webhook `currency` field + shop-currency `total_price`;
   backfill `totalPriceSet.shopMoney`), and the metric is labelled with shop
   currency + formatted through the Money helper. Added a currency guard so the
   recovered aggregate (revenue, count, rate numerator) only counts shop-currency
   rows (null treated as shop's; skipped when shop currency unknown) + a test.
4. **Settings** — fresh build (`docs/designs/settings.md`). Messaging policy only:
   `allow_utility` / `allow_marketing` / `require_opt_in` (Inbox consent gate) +
   `quiet_hours` (SendQueue). Behaviour proven in tests.
5. **Analytics** — fresh build (`docs/designs/analytics.md`). Daily series from
   `messages` + `checkouts`, shop-tz buckets, 7/30/90, honest empty state, `messages
   (shop_id, created_at)` index. Tests incl. timezone day boundaries.
6. **Billing** — fresh build (`docs/designs/billing.md`). Real Billing API plumbing;
   plans from `config/herald.php` (**empty**) → honest "not available" state.
7. **Other stubs** — none left (Settings was the last; Analytics/Billing were new).
8. **Nav** — added the 5 requested links in one commit.
9. **Final pass** — suites, Pint, tsc, build, TASKS, this report.

## Judgment calls (made without you, per the brief)

- **Recovered-revenue currency guard** filters the whole recovered aggregate
  (count + revenue + rate numerator) to shop currency, not just the revenue sum, so
  the "N recovered" count and the "$X" agree. Mixed currencies shouldn't actually
  occur (Shopify sends shop currency); this is defence-in-depth.
- **Settings scope** — I shipped *only* the four columns with a named backend
  reader and **dropped everything fake** in the old stub (business profile, webhook
  URL / verify-token / signature-verification toggle, click-to-chat QR, danger zone)
  and `default_language` (a dead column — nothing reads it). The policy lives on
  `whatsapp_connections`, so the Settings page needs a WhatsApp connection; with
  none it shows a "Connect first" state and links to Connection.
- **Analytics timezone bucketing** shifts by the shop's **current** UTC offset in
  SQL — exact for zones without DST (PKT/GST, Herald's market); a day within an hour
  of a DST transition could land in the neighbouring bucket. Documented in the design.
  COD-over-time is **left out** (no `confirmed_at` to date it); revenue and link
  clicks left out (not tracked). Chart is inline SVG (no charting lib — CSP allowlist).
- **Billing** — I invented **no** plans/prices (there were none, anywhere). Built
  the real flow and tested it with a config-injected plan + faked HTTP. The
  post-approval **confirm is folded into `GET /billing`** (self-heals a pending
  subscription), because a plain browser return from Shopify carries no session
  token to authenticate a dedicated confirm route. `returnUrl` deep-links into the
  embedded admin — needs a live-store check. Limits **not enforced** (none defined).
- **Nav** — added exactly the five you listed. **Left Contacts, Campaigns, Segments
  and Templates out** (built + routable, but not in your set).
- Code comments call Settings "(item 51)" and Analytics "(item 52)" — placeholder
  numbers; in TASKS they're item 38 (Settings, the last of the 11 pages) and item 50
  (Analytics). Cosmetic only.

## Skipped / stashed
Nothing. No piece was left broken; no `git stash`. Every commit went in green.

## Needs your decision
1. **Billing pricing** — define the real plans in `config/herald.php → billing.plans`
   (name / amount / currency / interval / trial / conversation_limit). Nothing can be
   charged until then; the page shows "Plans aren't available yet."
2. **Billing before launch** — register `app_subscriptions/update` in
   `shopify.app.toml` (item 44); verify the embedded `returnUrl` redirect on a live
   store; set `HERALD_BILLING_TEST=false` in production.
3. **Nav for the other built pages** — Contacts, Campaigns, Segments, Templates have
   routes + working pages but no sidebar link. In the nav, or reached another way?
4. **Settings home** — messaging policy lives on the WhatsApp connection, so Settings
   needs a connection. OK, or should it move to the shop so it's set before connecting?
5. **(Still open from last session)** Recovered-revenue card: the rate is
   phone-restricted (caption made true); the revenue total is all-recovered with a
   plain count caption. Fine, or make the whole card phone-restricted?

## Note
I could not capture harness after-shots: the in-app browser pane is hidden in this
non-interactive session and the harness's Polaris CDN script is blocked in the
sandbox, so the page never mounts there. Verification rests on typecheck + tests +
build (all green). Harness fixtures for `#/settings`, `#/analytics`, `#/billing`
are in place for your review.
