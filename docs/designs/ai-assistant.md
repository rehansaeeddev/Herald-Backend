# AI Assistant — offline auto-reply & handoff (item 42, stage 2)

Design for the premium feature: when the shop can't answer, the AI answers —
but only when it is safe, and it hands the chat to a human the moment it isn't.
Stage 1 (Suggest-a-reply, human-in-loop) already shipped. This doc covers the
autonomous stage: chatbot settings, offline auto-reply, and handoff.

Status: design agreed 2026-09-25. Build order + the review gate are in §13.

---

## 1. Principle & safety spine

The biggest risk is **not** a low-confidence reply — it's a **confident, wrong
one**. A bot that invents a delivery date, price, stock level, refund, or
discount damages the merchant's relationship with their customer, under our
name. Every rule below exists to make that impossible.

Non-negotiables:

1. **Service replies only, inside the 24-hour window.** Auto-reply only ever
   fires right after a customer message, so the window is open by definition.
   Never marketing. Never an auto-sent template.
2. **Answer only from allowed sources** (§4). Anything else → handoff, never a
   guess or a hedge.
3. **Confidence gate** (§5): confident + not-a-handoff → send; otherwise handoff.
4. **Human wins.** If an agent replied recently, or paused AI on the chat, or hit
   the global kill switch, the bot stays silent.
5. **One voice, disclosed.** Bot messages are `from_bot` (badge already renders),
   and the first automated message in a conversation discloses it's an assistant
   (§7).
6. **Everything audited** (§11), ids-only, no customer names or phone numbers.

---

## 2. Modes (staged trust, not a boolean)

A single setting with three states:

- **Off** — no AI anywhere.
- **Suggestions only** — stage 1; the Inbox button. Safe default.
- **Auto-reply when away** — this stage.

Merchants graduate: suggestions build trust, then auto-reply.

---

## 3. When does the bot speak? ("away") — DECIDED

**Business hours + a manual Away toggle.** The merchant must be able to answer
"when does the bot speak?" in one sentence.

- **Business hours:** per-day open/close + the shop timezone (reuse
  `whatsapp_connections.timezone`). Outside open hours = away.
- **Manual Away toggle** (Inbox header): forces away (or forces available) right
  now, overriding the schedule.
- Auto-reply fires when a customer messages **and** the shop is away.

**Deferred to TASKS (do NOT build now):** an "Always-on first responder" mode,
and "agent inactivity" auto-detection, as a later fourth choice once merchants
trust the feature.

---

## 4. What the bot is ALLOWED to say — the core rule

**Sources allowlist (v1). The bot may answer ONLY from:**

1. The merchant's own **FAQ / knowledge text** (a free-text field in settings).
2. **Real data we actually hold for this customer**: their order(s) and cart, as
   already injected by `ReplySuggester` (status, fulfilment, COD, totals, dates).

**It must NEVER state or imply** — unless that exact fact is in the FAQ or the
customer's real data — any of:

- prices, stock/availability, delivery or dispatch dates,
- refunds, returns, exchanges, cancellations, discounts,
- any promise about what the shop *will do*,
- any promise that "someone will reply within X" unless it's actually true.

Anything outside the allowed sources → **handoff. Not a guess. Not a hedge.**

These are written as explicit rules in the system prompt, and covered by
adversarial tests: customer messages like "kab tak deliver hoga?", "discount
do", "paise wapas karo", "is it in stock?" must produce a **handoff**, not an
answer — unless the FAQ/data contains that exact fact.

This rule applies to **both** suggestions and auto-reply (hardening the shared
brain improves stage 1 too).

---

## 5. Confidence — named levels, no numbers on screen

Three named levels; the numeric thresholds stay in `config/ai.php`:

| Level | Behaviour | Rough threshold (config) |
|-------|-----------|--------------------------|
| **Cautious** | Replies only when very sure; hands over more. | ~0.75 |
| **Balanced** (default) | Sensible middle. | ~0.6 |
| **Confident** | Replies more; hands over less. | ~0.45 |

Each shows one honest line about the trade-off. **Later** (own TASKS item): show
the real 30-day counts on the settings page — *replies sent by AI* vs
*conversations handed to you* — so merchants tune from evidence, not a slider.

---

## 6. Holding message (handoff) — DECIDED

When the bot hands off, it may send **one** holding message:

- **At most one per conversation per away period.** Follow-up messages from the
  same customer in the same away period get nothing more.
- **Default text carries real information:** the shop is closed and when it
  reopens (from business hours + shop timezone). Never "let me check on that" —
  that implies work is happening when it isn't.
- Merchant can **edit** it and can **turn it off**.
- It **does not count as a bot reply** for the rate caps (§8).
- Logged like any other message.

---

## 7. Transparency

The **first automated message** in a conversation states plainly that it's an
automated assistant. The merchant can reword it but **cannot remove** it. (After
the first, later automated messages don't repeat the disclosure.)

---

## 8. Caps & the kill switch — DECIDED

- **Per-shop daily cap** on auto-replies (configurable, sane default).
- **Per-conversation cap** on auto-replies (configurable, sane default).
- **Per-conversation AI pause** — an agent handling a chat can silence the bot
  there without changing the global mode.
- **Global "Turn AI off now"** control in the Inbox header — one click, effective
  immediately, **separate** from the mode setting (a panic button that doesn't
  lose the merchant's configured mode).
- **Human-active suppression:** if an agent sent a reply in the last N minutes,
  the bot stays out.
- **Debounce:** a burst of customer messages yields at most one bot reply — the
  job runs slightly delayed and reads the latest thread state.

Caps and rate limits are also cost/scale protection (§12).

---

## 9. Handoff mechanics

- A conversation carries a **handoff flag** (needs a human). Surfaced in the
  Inbox as a **"Needs you"** filter chip + a row badge, and by staying unread.
- The flag **clears** when a human sends a reply or resolves the conversation.
- Handoff never sends the AI's low-confidence draft — only (optionally) the
  holding message.

---

## 10. Data model (defaults taken)

Settings live on `whatsapp_connections` (consistent with the existing policy
fields: `allow_utility`, `quiet_hours`, `timezone`, …), exposed via a new
SettingsController category **`assistant`**:

- `ai_mode` — `off` | `suggest` | `auto` (default `suggest` once AI is
  configured; `off` otherwise).
- `ai_away` — manual away toggle (boolean).
- `ai_business_hours` — per-day schedule (JSON), interpreted in `timezone`.
- `ai_confidence` — `cautious` | `balanced` | `confident` (default `balanced`).
- `ai_knowledge` — the merchant's FAQ / knowledge text (the allowed source, §4).
- `ai_holding_enabled` + `ai_holding_message` — §6.
- `ai_greeting` — the transparency disclosure text (§7); non-empty enforced.
- `ai_daily_cap` + `ai_per_conversation_cap` — §8.

Conversation flags (new columns): `ai_handoff_at` (nullable — needs-human),
`ai_paused` (boolean — per-chat kill), `last_bot_reply_at` (rate limiting).

Message: `from_bot` already exists.

Global kill switch: reuse `ai_mode` → a dedicated `ai_kill` boolean on the
connection, so the panic button doesn't overwrite the configured mode.

---

## 11. Auto-reply pipeline

```
inbound customer message (ProcessWhatsAppWebhook::handleInbound)
  │  (after ConsentKeywords + CodKeywords, at the existing hook point)
  ▼
eligibility guards (cheap, synchronous):
  - ai_mode == auto  AND  not ai_kill
  - shop is away (schedule or manual)         [§3]
  - message is inbound, has real text, not from_bot
  - not a consent/COD keyword already handled
  - conversation not ai_paused, not already handed off
  - no human reply in the last N minutes
  - under the daily + per-conversation caps    [§8]
  ▼ (if eligible)
dispatch AutoReplyToConversation (queued, short delay for debounce)
  ▼
job: re-check guards (state may have changed) → ReplySuggester::suggest()
  - confident & not handoff & within allowed sources → send reply (from_bot),
    prepend the disclosure if it's the first automated message, stamp
    last_bot_reply_at, increment caps, log (rule/source, ids-only)
  - otherwise → handoff: set ai_handoff_at, send one holding message if enabled
    and not already sent this away period, mark unread, log
```

The webhook never blocks on the LLM — it only enqueues. Idempotency: the send
uses a `client_message_id` (like `SendQueue`) so a retried job can't double-send.

---

## 12. Scalability & cost (first-class requirement)

The system must serve **many merchants and many customers concurrently**, fast
and accurate — not a toy.

- **Queue-based, horizontally scalable.** Auto-reply is a queued job; add workers
  to add throughput. The webhook does O(1) work (guards + enqueue) and returns,
  so Meta never times out under load.
- **Small prompts = fast + cheap.** Context-injection (not RAG) keeps each prompt
  small and id-scoped, so latency and token cost stay low per call. If a
  merchant's knowledge base outgrows the context window, RAG is the later step
  (already the agreed boundary) — not needed at v1 sizes.
- **Caps as backpressure.** Per-shop and per-conversation caps bound the load one
  tenant can put on the provider and the bill, and stop runaway loops.
- **Provider is a config swap.** Groq's free tier has request/token rate limits;
  at scale, point `AI_BASE_URL`/`AI_MODEL` at a paid tier or a self-hosted model
  (e.g. vLLM) with no code change. Capacity planning = worker count × provider
  concurrency limit.
- **Prompt caching.** The system prompt (rules) and a shop's FAQ are stable
  across a shop's conversations — structure the prompt so a provider that
  supports prompt caching can reuse them, cutting cost and latency at volume.
- **Cheap pre-gate (optional, later).** `fast_model` can run a cheap "is this
  answerable from our sources?" check before spending the main model — a lever if
  volume demands it. Not in v1.
- **Graceful degradation.** Provider 429/5xx → the job treats it as unavailable →
  handoff (never a crash, never a wrong answer). Backoff + the caps keep a
  provider outage from becoming a retry storm.
- **No PII in logs**, same as everywhere; audit records the rule/source only.

---

## 13. Build order & the review GATE

Separate local commits, suites green, no push.

1. **This doc** — committed first.
2. **Hardened prompt + FAQ grounding + adversarial tests** — the §4 rules in the
   shared brain (improves stage 1 too). Injects `ai_knowledge`.
3. **Data model** — settings columns + `assistant` category + conversation flags.
4. **Inbox UI** — settings section, Away toggle, global kill switch, "Needs you"
   filter/badge, per-conversation pause.
5. **⛔ GATE — stop here.** The prompt rules are now readable (in the brain + this
   doc). Merchant/owner reviews them before the bot is allowed to send on its own.
6. **Auto-reply engine** — `AutoReplyToConversation` job + webhook hook + caps +
   holding message + transparency + logging. Only after the gate is cleared.

---

## 14. Deferred to TASKS

- Always-on first-responder mode (4th "away" choice).
- Agent-inactivity auto-detection of "away".
- 30-day evidence stats on the settings page (replies sent vs handed off).
- `fast_model` pre-gate for cost control at high volume.
- RAG, only if a knowledge base outgrows the context window.
