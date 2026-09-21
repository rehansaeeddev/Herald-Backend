# Billing — design

Fresh build.

## How the old app did it (read-only check)

The Node `app.billing.tsx` was **entirely fake**: `PLANS` (Starter $9 / Growth $29
/ Scale $99), `currentPlan`, usage, overage and invoices were all hardcoded
literals in the page. The "Confirm plan" button fired a toast ("Redirecting to
Shopify…") — **no `appSubscriptionCreate`, no Billing API call, no config, no
persisted plan/price/limit anywhere.** `shopify.server.ts` had no billing config.

**So there are no real plans/prices/limits to port.** Per the brief: build the
plumbing, read plans from `config/herald.php` (empty), and show an honest "not
available yet" state. **Flag: pricing must be decided before Billing can go live.**

## Source of plans

`config/herald.php` → `billing.plans` (empty by default). Each plan, when defined:
`['key','name','amount' (float),'currency','interval' ('EVERY_30_DAYS'|'ANNUAL'),
'trial_days' (int),'conversation_limit' (int|null)]`. `billing.test` (default
**true** — test charges everywhere; production must set `HERALD_BILLING_TEST=false`
to bill real cards).

## Uses Shopify Billing API (not managed pricing)

Managed pricing would move plan definition into the Partner Dashboard; we keep it
in-app via the Billing API so limits/usage stay in our data. Flow:

1. **`POST /billing/subscribe { plan }`** → validates the key against config;
   unknown/none → 422 `plan_unavailable`. Runs `appSubscriptionCreate`
   (`AdminApi::graphql`) with the plan's recurring price, `test` flag and
   `returnUrl` = the embedded Billing page. Stores `subscription_id` +
   `billing_status='pending'` on the shop, returns `{ confirmation_url }`. The
   client redirects the top window there; the merchant approves in the Shopify
   admin. Shopify errors → 502 `billing_failed`; token expiry → 409 `reauth_required`.
2. **Return** lands back on `/app/billing`. **`GET /billing`** self-heals: when the
   shop is `pending` with a `subscription_id`, it re-queries the subscription's live
   status and promotes it (active/declined/…). No separate confirm route (a plain
   browser return carries no session token to authenticate).
3. **Webhook `app_subscriptions/update`** (HMAC-verified by the existing
   `shopify.webhook` middleware) keeps status fresh — activation, cancellation,
   decline, freeze. Matches by `admin_graphql_api_id`, writes the lowercased status;
   a cancelled/expired/declined subscription clears the plan.
   **Flag: add `app_subscriptions/update` to shopify.app.toml at deploy (item 44).**

## Endpoints
- `GET /billing` → `{ plans, current: { plan, status }, usage: { conversations_this_month }, test }`.
  `usage.conversations_this_month` is a real count (conversations created since the
  1st, shop tz). Empty `plans` → the page shows "Plans aren't available yet."
- `POST /billing/subscribe { plan }` → `{ confirmation_url }`.

## Shop columns (new — migration)
`plan` (string, nullable), `billing_status` (string, nullable: active | pending |
cancelled | declined | frozen | expired), `subscription_id` (string, nullable —
Shopify AppSubscription GID).

## Limits
`conversation_limit` is read from a plan but **not enforced** — no plan defines one
yet, and the brief says enforce only if limits are actually defined. When a real
plan sets a limit, enforcement (gate sends past the cap) is a follow-up. Recorded
in TASKS.md.

## Dummy check
No hardcoded plans/prices/usage/invoices. Plans come from config (empty). Current
plan/status come from the shop, set only by a real Shopify subscription (create +
live status + webhook). Usage is a real conversation count. The empty state is
honest, not a fake catalogue.

## Tests (Shopify HTTP always faked — never a real charge)
- show: empty plans → `plans:[]` + usage; a config-injected test plan → it appears.
- subscribe: no plans → 422 `plan_unavailable`; with a config plan → fakes
  `appSubscriptionCreate`, returns `confirmation_url`, stores pending + subscription_id.
- show self-heal: pending shop + faked `AppSubscription status=ACTIVE` → flips to active.
- webhook: HMAC-signed `app_subscriptions/update` with `CANCELLED` → status cancelled, plan cleared.
