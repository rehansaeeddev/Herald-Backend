# Analytics — design

Fresh build. A daily time-series view of activity Herald **already stores** — the
Dashboard shows point-in-time totals; this shows the trend over a range. Every
number is sourced; nothing derived from data we don't have.

## What's on the page

One endpoint, `GET /api/herald/analytics?range=30`.

**Range:** `range` ∈ {7, 30, 90} days (default 30, max 90). Anything else →
422 `invalid_range_days`.

**Daily series** — one point per day, oldest→newest, **bucketed by the shop's
timezone** (zero-filled so gaps show as 0, not missing):

| Field | Source (named) |
|---|---|
| `sent` | `messages` — outbound with status in (sent, delivered, read), by `created_at` |
| `delivered` | subset with status in (delivered, read) |
| `read` | subset with status = read |
| `inbound` | `messages` — inbound, by `created_at` |
| `carts_recovered` | `checkouts` — status=recovered, by `recovered_at` |

**Totals** over the range: the sum of each series field.

**`has_data`**: false when the whole range is empty (no sent, inbound, or
recovered) → the page shows an honest empty state, not a wall of zeros.

### Left out (and why)
- **Revenue attribution** — roadmap item; nothing attributes an order to a send.
- **Read / click on links** — no link instrumentation; `read` here is the
  WhatsApp read receipt on our own messages, which we do store.
- **COD confirmations over time** — `orders.cod_status` is a *current* flag with no
  `confirmed_at` timestamp, so a daily confirmation series would be misdated. Left
  out until a `confirmed_at` exists (noted in TASKS.md). (The Dashboard/Carts COD
  *rate* stays — it's point-in-time, honestly sourced.)
- **Campaign vs automation split** — those sends are already in `sent`; splitting
  needs a per-message source we don't index yet. Not faked.

## Timezone day boundaries

Days are bucketed in the shop's timezone. The window's lower bound is the exact
shop-tz start-of-day converted to UTC (Carbon handles DST there). The per-row day
label is computed **in SQL** by shifting the UTC timestamp by the shop's current
UTC offset, then taking the date — driver-aware (`date(col,'±N seconds')` on
SQLite, `DATE(col + INTERVAL N SECOND)` on MySQL). This uses the *current* offset,
so it's exact for zones without DST (Herald's market — PKT/GST are fixed +5/+4);
for a DST zone a day within an hour of a transition could land in the adjacent
bucket. Documented, not hidden. Aggregation is entirely in SQL; PHP only
zero-fills the day list (≤ 90 entries), it never counts rows.

## Indexes

`messages` has `unique(shop_id, wa_message_id)` and `index(conversation_id, id)` —
neither serves `shop_id = ? AND created_at BETWEEN …` (the range scan this and the
Dashboard metrics both run). **Add `index(messages.shop_id, created_at)`.**
`checkouts` already has `index(shop_id, status, abandoned_at)`; the recovered set
is small and the `(shop_id, status)` prefix narrows it, so no new checkouts index.

## Endpoint shape
```
GET /api/herald/analytics?range=30 →
{
  range_days: 30,
  timezone: "Asia/Karachi",
  has_data: true,
  totals: { sent, delivered, read, inbound, carts_recovered },
  series: [ { date: "2026-08-23", sent, delivered, read, inbound, carts_recovered }, … ]
}
```

## Tests
- shape + range: default 30, `range=7`/`90` return that many days; `range=5` → 422
  `invalid_range_days`.
- aggregation: messages/checkouts on specific days land in the right day buckets and
  totals; out-of-range excluded; shop-scoped.
- **timezone boundary:** a message at 23:30 UTC for an Asia/Karachi shop (+5) falls
  on the *next* local day; one just after local midnight lands on the right day.
- empty shop → `has_data:false`, series all zero.
