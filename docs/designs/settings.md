# Settings — design (Shopify-admin layout)

Reworked from the first flat "messaging policy" build into a Shopify-admin-style
**settings hub**: a two-column page with a left category nav and right content
cards, one route per category. The real editable settings are unchanged
(`whatsapp_connections` columns) — this is a layout + API-shape change plus one new
column (message expiry).

> Built from the written spec + Shopify's standard Settings layout; the attached
> screenshot wasn't available in the build context, so the exact spacing/glyphs
> should be eyeballed against it.

## Layout
- Two columns. **Left**: a nav card — shop name + `.myshopify.com` domain (from
  `useShop`), a client-side search that filters category names, and the category
  list (each an `s-icon` + label, active one highlighted). No staff footer.
- **Right**: the active category — title with its icon, then stacked `s-section`
  cards: heading + subdued description, grouped rows (icon / title / subtitle /
  chevron → a Herald page), form fields with helper text, and an optional grey
  footer band with a note + link.
- Polaris web components + the app's established controls: `TextInput`
  (`s-text-field`), the native-styled `Select`, native checkboxes/radios (the app
  found `s-select`/`s-choice-list`/`s-checkbox` unreliable), `s-box`/`s-icon`/`s-badge`,
  and native `<button>` rows for the nav/clickable rows (no `s-clickable` in the
  typings). Icons are `s-icon type=…` (App Bridge set; degrade to no glyph if a name
  isn't in the set — cosmetic).
- App Bridge nav keeps ONE "Settings" item; the category nav lives inside the page.

## Routing
- `/app/settings/:category`. `/app/settings` → `/app/settings/general` on desktop.
- Mobile (`max-width: 768px`): `/app/settings` shows the nav as a full-width list;
  a category opens its page with a **Back** action to the list.
- Chevron rows link to existing Herald pages (Connection, Billing, Contacts,
  Activity) — no dead rows, no new sub-routes needed (editable settings are inline
  fields, as in Shopify's own inline setting cards).

## Saving (App Bridge contextual save bar)
- A `<form data-save-bar>` per category: App Bridge shows the contextual bar on the
  first change, **Save** submits (validate → PATCH only the changed fields → reseat
  the baseline), **Discard** resets to the loaded values, and leaving dirty triggers
  leave-confirmation. Validation errors render inline under the field with the
  `errors.php` code's message. (Only visible in the real admin — the harness stubs
  App Bridge; verify the bar on a live store.) The dirty/diff/validate logic is pure
  and unit-tested.

## Categories → fields → source → behaviour

| Category | Field | Source (column/endpoint) | Editable? | Behaviour |
|---|---|---|---|---|
| **General** | Store name, domain, currency, time zone | `shops.name/domain/currency/timezone` (Shopify-synced) | read-only | Display; footer link "To change your time zone, go to Shopify settings" → `shopify://admin/settings/general` |
| **WhatsApp** | Number, display name, status badge | `whatsapp_connections.phone_number/display_name/status` | read-only | Chevron row → Connection page (the connect flow lives there) |
| **Sending** | Quiet hours (HH:MM-HH:MM) | `whatsapp_connections.quiet_hours` | ✅ | `SendQueue::quietHoursResume` postpones a due send to the window's end (`quiet_hours` outcome) |
| **Sending** | Message expiry (hours) | `whatsapp_connections.send_expiry_hours` (**new**, null→config default 24) | ✅ | Sets `scheduled_sends.expires_at = run_at + N h`; `SendQueue` marks a past-expiry send `expired` |
| **Customer consent** | Message types (utility / marketing) | `whatsapp_connections.allow_utility` / `allow_marketing` | ✅ | `Inbox::assertTemplateAllowed` blocks a disabled category (`category_disabled`) |
| **Customer consent** | Require opt-in (utility) | `whatsapp_connections.require_opt_in` | ✅ | Utility only reaches `subscribed` contacts (`not_opted_in`). Marketing always needs opt-in. |
| **Customer consent** | Opt-in sources · STOP/START | `ConsentKeywords` (inbound webhook) | read-only | Explanation; STOP/START handled automatically. Link to Contacts. |
| **Plan & billing** | Current plan | Billing page | read-only | Chevron row → Billing page |
| **Data & privacy** | What Herald stores · export · uninstall | Contacts export (`/contacts/{id}/export`), GDPR redact | read-only | Explanation + chevron to Contacts (per-contact export); privacy-policy link only if `config('herald.privacy_url')` is set |
| **Resources** | Activity log | `/activity` page | read-only | Chevron row → Activity page; support link only if `config('herald.support_url')` set |

A category with nothing real is hidden — here all seven have real content.

## Backend
- `GET /settings` → grouped `{ connected, general, whatsapp, sending, consent }`
  (billing / data / resources are static/navigational — no server data needed).
- `PATCH /settings/{category}` for `sending` and `consent` only (others → 404). Partial
  bodies (only-changed). No connection → 409 `not_connected`.
- New column `whatsapp_connections.send_expiry_hours` (unsigned, nullable). `Shop::
  sendExpiryHours()` returns it or the config default; the five enqueue sites use it.
- Errors: keep `invalid_quiet_hours`; add `invalid_expiry` (1–72 hours).

## Tests
- Backend: grouped read (connected + not); PATCH sending/consent persist + validation
  (`invalid_quiet_hours`, `invalid_expiry`, `not_connected`, non-editable category 404);
  behaviour proofs — disabling a category blocks a send, dropping opt-in reaches a
  non-subscribed contact (via the save endpoint), **message expiry sets a scheduled
  send's `expires_at`** to run_at + N h; quiet-hours postponement cited from
  `SendQueueTest`.
- Frontend: route per category; nav search filter; save/discard dirty + only-changed
  diff (pure helpers); mobile list → category → back (viewport hook). Harness fixtures
  per category.
