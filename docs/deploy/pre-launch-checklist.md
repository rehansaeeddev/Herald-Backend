# Herald — pre-launch checklist

The gates that must clear before Herald goes live on the Shopify App Store —
especially the ones that depend on a **third party** (Shopify review, Meta) and
have lead time. Track these early; none should be discovered late.

Legend: **[external]** waits on someone outside the team · **[internal]** we
control it. Status reflects `TASKS.md` at time of writing — re-check before
submitting.

---

## 1. Protected Customer Data (PCD) approval  **[external]** — item 48
- **What:** Shopify approval to access Protected Customer Data (customer name,
  email, **phone number**). Requested in the Partner Dashboard → API access.
- **Why it blocks:** Herald keys contacts by phone (`wa_id`). Without PCD,
  customer phone/name/email come back empty from Shopify — customer search and
  contact enrichment degrade (the code is already PCD-graceful, but the feature
  is hollow without it).
- **Needed:** submit the PCD request with a data-protection description; allow
  review lead time. Confirm the app only requests the PCD levels it uses.
- **Status:** ⬜ not submitted.

## 2. Billing  **[internal, + Shopify review]** — item 49
- **What:** real subscription plans via Shopify's Billing API.
- **Why it blocks:** plumbing is built but **plans ship EMPTY** — the Billing
  page shows "Plans aren't available yet" until pricing is set, so nothing can
  be charged.
- **Needed:**
  - [ ] **Decide pricing** and define plans in `config/herald.php → billing.plans`
    (name / price / interval / trial / conversation_limit).
  - [ ] Register `app_subscriptions/update` in `shopify.app.toml` (see item 44)
    so Shopify sends status changes.
  - [ ] Set **`HERALD_BILLING_TEST=false`** in production (test charges off).
  - [ ] Verify the embedded `returnUrl` redirect on a live store.
- **Status:** 🟡 plumbing done, pricing + prod flags pending.

## 3. GDPR / compliance webhooks  **[internal]** — items 24, 57
- **What:** the three mandatory Shopify compliance webhooks:
  `customers/data_request`, `customers/redact`, `shop/redact`.
- **Why it blocks:** **App Store approval requires all three**, verified working.
- **Needed:**
  - [ ] Declared in `shopify.app.toml` + Partner Dashboard, delivered by
    `shopify app deploy`.
  - [ ] Confirm on a live store: `customers/redact` and `shop/redact` erase the
    customer's DB rows **and** their cached media from the media disk (item 57);
    `customers/data_request` records the request; audit logs stay ids-only.
- **Status:** ✅ built & tested (items 24, 57); ⬜ verify on the live store after cutover.

## 4. App Store listing assets  **[external review]**
- **What:** everything the App Store listing needs.
- **Why it blocks:** the listing can't be submitted without these, and review
  checks them.
- **Needed:**
  - [ ] App icon + banner, and **screenshots** of real pages (no empty states —
    reviewers flag empty/placeholder pages; see the item-38 nav rule).
  - [ ] Listing copy: name, tagline, description, feature list, categories.
  - [ ] **Privacy policy URL** and data-handling disclosures (must match the PCD
    request and the GDPR behaviour above).
  - [ ] Support contact / support URL, and an emergency developer contact.
  - [ ] Demo store or test credentials + reviewer instructions (how to connect a
    WhatsApp test number, how to see the inbox working).
  - [ ] Pricing shown on the listing matches `billing.plans`.
- **Status:** ⬜ not started.

## 5. Node cutover  **[internal]** — items 44, 45
- **What:** switch the live app from the old Node server to this Laravel backend,
  then delete the Node code.
- **Why it blocks:** today both exist; **only one app can own the Meta webhook
  for a number**, and Shopify points at one URL. Launch must be unambiguous.
- **Needed:**
  - [ ] Point `shopify.app.toml` at the Laravel server + `shopify app deploy`
    (registers all webhooks, incl. `app_subscriptions/update` and the GDPR ones).
  - [ ] Re-point the Meta webhook callback to `/webhooks/whatsapp` with the
    production `WHATSAPP_VERIFY_TOKEN` (this stops the Node app receiving them).
  - [ ] Smoke test end-to-end on the live store, then **delete the Node code**
    (item 45).
- **Status:** ⬜ pending — to be done deliberately on its own run, not squeezed
  between feature commits.

---

## Related gates (not on the five above, but don't get surprised)

- **Production stack** — item 46: MySQL, Redis queue, HTTPS host, backups,
  monitoring, and the running queue worker + scheduler. See `runbook.md`. A
  launch blocker in its own right.
- **Real Meta template approval** — every template a merchant sends in
  production must be genuinely **approved at Meta**, not just in our DB. The dev
  shortcut (`herald:dev-approve-templates`) refuses outside local/development; a
  template approved only locally now returns an honest `template_rejected` on
  send (see the guard commit). Don't ship a store relying on locally-approved
  templates.
- **API version** — item 47: `shopify.app.toml` and `config/shopify.php` are
  pinned to `2026-07`; bump both to `2026-10` once it's GA (a test guards that
  they stay aligned).
