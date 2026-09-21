# Settings — design

Fresh build (not a port). The old `app.settings.tsx` stub was mostly fake — local
writes that changed nothing, security toggles we must never expose, and profile
fields we can't push to Meta. This page carries **only settings that change real
backend behaviour**, and nothing that already lives on another page.

## What's on the page

One **"Messaging policy"** section. Every control maps to a `whatsapp_connections`
column with named backend behaviour:

| Control | Column (today) | What it changes | Default |
|---|---|---|---|
| Send utility messages | `allow_utility` (bool) | Off → `Inbox::assertTemplateAllowed` blocks every utility/authentication template with `category_disabled` (order confirmations, shipping, COD requests, cart recovery all stop). | on |
| Send marketing messages | `allow_marketing` (bool) | Off → marketing templates blocked with `category_disabled` (campaigns/promos stop). | on |
| Require opt-in for utility messages | `require_opt_in` (bool) | On → utility templates only reach `subscribed` contacts (`not_opted_in` otherwise). Marketing **always** requires opt-in regardless of this flag. | on |
| Quiet hours | `quiet_hours` (string `HH:MM-HH:MM`, or empty) | `SendQueue::quietHoursResume` postpones any send due inside the window (connection tz → shop tz → UTC) to the instant it ends — nothing is dropped. Empty = no quiet hours. | none (null) |

All four are existing columns (migration `2026_09_17_000100`), so nothing new is
stored.

### Deliberately NOT here (and why)
- **WhatsApp connection / credentials / test numbers** → stay on the **Connection**
  page (the page links there). No duplication.
- **`default_language`** → dead column, drives no behaviour anywhere in the backend
  (`grep` finds no reader). Dropped rather than shown as a fake control.
- **Business profile (display name, category, description), webhook URL / verify
  token / signature-verification toggle, click-to-chat QR, danger zone** → dropped:
  they change nothing in our backend (profile fields would need a Meta profile push
  we don't have; the webhook verify + HMAC are app-level and always-on — a
  merchant-facing "turn off signature verification" is a security foot-gun we won't
  ship), or they belong on Connection.

## Endpoints

- `GET /api/herald/settings` → `{ connected: bool, messaging: { allow_utility,
  allow_marketing, require_opt_in, quiet_hours } }`. When there's no connection row,
  `connected:false` and `messaging` echoes the column defaults (page renders the
  controls read-only with a "Connect WhatsApp first" link).
- `PUT /api/herald/settings` → validates, saves onto the shop's connection, returns
  the same shape. No connection row → **409 `not_connected`** (can't set a messaging
  policy before WhatsApp is connected).

## Validation & error codes
- `allow_utility`, `allow_marketing`, `require_opt_in`: `required|boolean`.
- `quiet_hours`: `nullable`; empty string (clears it) or `HH:MM-HH:MM` in 24-hour
  time. Anything else → **422 `invalid_quiet_hours`** (new).
- No connection on save → **409 `not_connected`** (existing message).

## Dummy check
Every control is a real column with a named reader (`Inbox` gate / `SendQueue`).
No control that changes nothing; no fake toast — the page shows the API's real
success/failure. Save is explicit (a Save button), not an autosave that lies.

## Tests
- read: connected → current values; not connected → `connected:false` + defaults.
- save: persists all four; response echoes them; shop-scoped.
- validation: bad `quiet_hours` → 422 `invalid_quiet_hours`; non-boolean → 422.
- no connection → save 409 `not_connected`.
- **behaviour proof (through the save endpoint):**
  - save `allow_utility=false` → a utility recovery send is blocked (`category_disabled`).
  - save `require_opt_in=false` → a utility send reaches a non-subscribed contact.
  - `allow_marketing` gate + `quiet_hours` postponement already proven by
    `InboxReplyTest` (marketing → `category_disabled`) and
    `SendQueueTest::test_postpones_to_the_end_of_quiet_hours`.
