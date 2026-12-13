# 01 — Requirements Analysis: Night Watch

> **Source of Truth**: Extracted directly from [Night_Watch_Problem_Statement.pdf](file:///e:/Night-Watch/docs/Night_Watch_Problem_Statement.pdf), [Night_Watch_Rule_Language.pdf](file:///e:/Night-Watch/docs/Night_Watch_Rule_Language.pdf), and [Night_Watch_Night_0.json](file:///e:/Night-Watch/docs/Night_Watch_Night_0.json).
> Note: `Night_Watch_Participant_Guidelines.pdf` (referenced in Problem Statement §About This Document) is not present in `docs/`; rules of conduct and submission form mechanics outside the problem statement are outside workspace visibility.

---

## 1. System Purpose

**Night Watch** is a stateless-to-the-caller, stateful-per-session real-time banking fraud detection HTTP service for a simulated bank (Byte City Bank). An automated grader streams events for multiple concurrent simulated nights (`session_id`) to the service. For every event delivery, the service must:

1. Place valid events in strict `seq` order within their `session_id` (handling out-of-order waves, dropped events with bounded gap waiting, and duplicate deliveries).
2. Maintain isolated per-night state: account balances, reserved holds, permanent freezes, analyst hourly capacity, confirmed fraudster payees, live ruleset, and full event history.
3. Compile spoken-English fraud rules into exact executable rules using the published Keyword Table and wording conventions.
4. Evaluate the decision pipeline and return the exact deterministic JSON response synchronously in the HTTP response.

No frontend is required or judged. No callbacks or outbound polling endpoints exist.

---

## 2. Functional Requirements

### 2.1 API Endpoints & HTTP Behaviour

The service exposes two public HTTPS endpoints:

| Method | Path | Purpose | Expected Response |
| :--- | :--- | :--- | :--- |
| `GET` | `/health` | Readiness probe before first night (grader waits up to 90 s). | HTTP `200`, `{"status":"ok"}` |
| `POST` | `/decide` | Synchronous processing of one event JSON object. | HTTP `200`, `400`, `409`, or `422` JSON |

#### HTTP Status Semantics (`POST /decide`)

| HTTP Status | Body | Meaning & Grader Behaviour |
| :--- | :--- | :--- |
| `200` | Valid decision JSON object | Graded field-by-field (`decision`, `reason_codes`, `matched_rules`, `actions`, `balance_after`, `facts`). |
| `400` | `{"error":"<CODE>"}` | Validation error (`MALFORMED_JSON`, `MISSING_FIELD`, `INVALID_FIELD`, `UNKNOWN_TYPE`, `UNKNOWN_SESSION`, `UNKNOWN_ACCOUNT`). Changes **no state**, is **not stored**, and **does not take its `seq`'s turn**. |
| `409` | `{"error":"<CODE>"}` | Sequencing/idempotency conflict (`PAYLOAD_MISMATCH`, `STALE_SEQ`). |
| `422` | `{"error":"COMPILATION_FAILED"}` | Allowed **only** on `SESSION_START` or `RULES_UPDATE` when English rules fail compilation. **Takes its `seq`'s turn** and a duplicate receives `422`. Never the expected answer (fails that event's checks and leaves rules empty/unchanged). |
| Other / non-JSON / > 8 s | — | Timeout or protocol failure; every check on that event fails and event has no monetary effect. |

---

### 2.2 Request Schema & Event Types

#### Common Envelope (Every Event)

| Field | Type | Rules |
| :--- | :--- | :--- |
| `session_id` | `string` | Required. Identifies the isolated simulated night. |
| `seq` | `integer` | Required. `1..N`. Event identity and strict order within the night. |
| `type` | `string` | Required. One of the 15 supported event types below. |
| `ts` | `timestamp` | Required. `YYYY-MM-DDTHH:MM:SS+06:00` (whole seconds, Bangladesh time). Strictly increasing with `seq`. |
| `received_at` | `timestamp` | Required. Same format; never earlier than `ts`, arbitrarily network-delayed. **Never used by any rule or pipeline step.** |

Unlisted extra fields may appear on any event and **must be ignored**.

#### Supported Event Types (15 Total)

| Event `type` | Category | Required Extra Fields (Optional noted) | Expected Response / Behaviour |
| :--- | :--- | :--- | :--- |
| `SESSION_START` | Lifecycle | `config` (`night_start`, `night_end`, `hold_capacity_per_hour`, `gap_timeout_ms`, `accounts[]`, `rules`) | Always `seq = 1`. Sent alone; grader awaits ACK before sending other events. Initializes session, accounts, and initial ruleset. Returns `ACK` (or `422` with empty ruleset if compilation fails). |
| `SESSION_END` | Lifecycle | None | Always `seq = N`. Marks end of night; returns `ACK`. |
| `RULES_UPDATE` | Control | `rules` (`version`, `default`, `rules[]`) | Replaces the active ruleset for subsequent events in `seq` order. Returns `ACK` (or `422` keeping prior ruleset if compilation fails). |
| `ANALYST_VERDICT` | Control / Resolution | `ref_seq` (int), `verdict` (`FRAUD` \| `LEGIT`) | Returns `ACK`. Resolves open `HOLD` at `ref_seq` and updates `counterparty.confirmed_fraud` if `verdict == FRAUD` on a `TRANSFER`. |
| `LOGIN` | Non-money | `customer`, `device_id`, `geo`, `success` (bool) | Stored in history; returns `ACK`. |
| `DEVICE_CHANGE` | Non-money | `customer`, `old_device_id`, `new_device_id` | Stored in history; returns `ACK`. |
| `SIM_SWAP` | Non-money | `customer` | Stored in history; returns `ACK`. |
| `PASSWORD_RESET` | Non-money | `customer`, `device_id`, `method` | Stored in history; returns `ACK`. |
| `BENEFICIARY_ADD` | Non-money | `customer`, `beneficiary` (`account_id`, `bank`, `name`) | Stored in history; returns `ACK`. |
| `SALARY_CREDIT` | **Money-in** | `customer`, `account_id`, `amount`, `source` | Credits `account_id` immediately (even if frozen). No rule evaluation. Returns `APPROVE`, `["NONE"]`, `balance_after`, `explanation`. |
| `REMITTANCE_IN` | **Money-in** | `customer`, `account_id`, `amount`, `source_country` | Credits `account_id` immediately (even if frozen). No rule evaluation. Returns `APPROVE`, `["NONE"]`, `balance_after`, `explanation`. |
| `TRANSFER` | **Money-out** | `customer`, `account_id`, `amount`, `rail` (`NPSB`\|`BEFTN`\|`RTGS`\|`INTERNAL`), `device_id`, `geo`, `counterparty` (`account_id`, `bank`, `name`, `first_seen` [date\|null, key required]), `memo` (optional/nullable) | Runs full decision pipeline. If `rail == INTERNAL`, `counterparty.account_id` must exist in `config.accounts` (`400 UNKNOWN_ACCOUNT` otherwise). |
| `MFS_CASHOUT` | **Money-out** | `customer`, `account_id`, `amount`, `agent_id`, `geo`, `memo` (optional/nullable) | Runs full decision pipeline. |
| `CARD_TXN` | **Money-out** | `customer`, `account_id`, `amount`, `card_id`, `merchant` (`id`, `category`, `country`), `entry_mode` (`ONLINE`\|`POS`) | Runs full decision pipeline. |
| `BILL_PAY` | **Money-out** | `customer`, `account_id`, `amount`, `biller_category` | Runs full decision pipeline. |

#### Customer Block Fields
Repeated on every customer event; immutable within a night; each customer owns exactly one account:
- `id` (string `C-...`)
- `segment`: `STUDENT` | `SALARIED` | `BUSINESS` | `ELDERLY` | `EXPAT_FAMILY` | `GENERAL`
- `age_band`: `18-25` | `26-35` | `36-45` | `46-59` | `60+`
- `account_age_days` (int), `last_active_days` (int), `avg_monthly_out` (int, may be `0`), `home_geo` (string)

#### Validation Error Codes (HTTP `400` / `409` / `422`)
- `400 MALFORMED_JSON`: Body is not valid JSON or not a JSON object.
- `400 MISSING_FIELD`: A required field is absent or `null` (exceptions: `memo` may be absent or `null`; `counterparty.first_seen` key is required but its value may be `null`).
- `400 INVALID_FIELD`: Wrong JSON type or impossible value (e.g., non-integer or non-positive `amount`, non-positive `seq`, unknown `rail` / `segment` / `age_band` / `entry_mode` / `verdict`, malformed timestamp or date).
- `400 UNKNOWN_TYPE`: `type` is not one of the 15 event types.
- `400 UNKNOWN_SESSION`: `session_id` has not had a `SESSION_START` (for any event other than `SESSION_START`).
- `400 UNKNOWN_ACCOUNT`: Money event's `account_id`, or `INTERNAL` transfer's `counterparty.account_id`, is not in `config.accounts`.
- `409 PAYLOAD_MISMATCH`: A `seq` already received in this session arrives with a different payload.
- `409 STALE_SEQ`: A valid event arrives for a `seq` that the night has already moved past without processing (given up after `gap_timeout_ms`).
- `422 COMPILATION_FAILED`: Ruleset English could not be compiled (`SESSION_START` or `RULES_UPDATE`).

---

### 2.3 Response Schema (`HTTP 200`)

For **non-money events** (`SESSION_START`, `SESSION_END`, `RULES_UPDATE`, `ANALYST_VERDICT`, `LOGIN`, `DEVICE_CHANGE`, `SIM_SWAP`, `PASSWORD_RESET`, `BENEFICIARY_ADD`):
```json
{"decision":"ACK","reason_codes":["NONE"],"matched_rules":[],"actions":[]}
```
(`balance_after` and `facts` omitted or null/empty as per §8.2; Night 0 omits `balance_after`, `facts`, and `explanation` on all non-money events.)

For **money events** (`SALARY_CREDIT`, `REMITTANCE_IN`, `TRANSFER`, `MFS_CASHOUT`, `CARD_TXN`, `BILL_PAY`):
- `decision`: `"APPROVE"` (money-in or money-out), `"HOLD"`, or `"DECLINE"` (money-out only).
- `reason_codes`: Ordered array of fraud family codes (`ACCOUNT_TAKEOVER`, `MULE_ACTIVITY`, `SOCIAL_ENGINEERING_SCAM`, `CARD_TESTING`, `DORMANT_REACTIVATION`), `["NONE"]`, or system code (`["ACCOUNT_FROZEN"]`, `["INSUFFICIENT_FUNDS"]`, `["HOLD_CAPACITY_EXCEEDED"]`).
- `matched_rules`: Array of matched rule `id`s in evaluation order (`[]` if none matched or rules were not evaluated).
- `actions`: `[]` or `[{"type":"FREEZE","account_id":"<account_id>"}]`.
- `balance_after`: Integer available balance of `account_id` after this event.
- `facts`: Included for events reaching Step 4 (Rule engine). Contains the computed value (or `null` if missing) of **every built-in fact and every `f.*` feature read by any `enabled: true` rule of the live ruleset**, even if a rule stopped early or short-circuited. Must **never** echo `event.*` fields, disabled rules' facts, or features no enabled rule reads.
- `explanation`: Required non-scored string explaining the decision faithfully to the rules and facts.

---

### 2.4 Session Lifecycle, Ordering, Idempotency & Concurrency

1. **Session Isolation**: Every `session_id` is completely isolated. No balances, freezes, holds, fraudster flags, rulesets, sequences, or history leak across sessions.
2. **Sequence & Out-of-Order Waves**:
   - Events in a night are numbered `seq = 1..N`.
   - `SESSION_START` (`seq = 1`) arrives first and alone; subsequent events may arrive out of order (stagger inside an out-of-order wave <= 100 ms) or be dropped.
   - An arrived valid event with `seq > next_expected_seq` must wait up to `config.gap_timeout_ms` (1500 ms) for missing lower sequence numbers before those missing slots are given up and skipped.
   - Once a slot is given up, a late copy of that `seq` (arriving >= 4 s later) must receive `409 STALE_SEQ`.
3. **Duplicate Delivery (Idempotency)**:
   - Same `session_id`, `seq`, and payload -> must return **the exact response given the first time** (including `balance_after`, `facts`, `decision`, `reason_codes`, `matched_rules`, `actions`, or `422`), even if rulesets or balances changed afterwards.
   - Same `session_id`, `seq`, **different payload** -> `409 PAYLOAD_MISMATCH`.
4. **Concurrency**:
   - Multiple nights run simultaneously.
   - Within a single night, rush-hour bursts of up to ~30 concurrent requests (including multiple concurrent requests for the same account) arrive simultaneously.
   - All balance checks, ledger updates, hold reservations, capacity increments, and sequential history reads must be strictly serialized in `seq` order per session with zero race conditions or double-spending.

---

### 2.5 Bank Mechanics & Decision Pipeline

#### Account & Ledger Rules
- Each `A-` account starts with opening `balance` from `config.accounts`.
- `available_balance` = opening balance + all credits so far - all approved debits - all open reserved holds.
- `APPROVE` (money-out): permanently debits `amount`. If `TRANSFER` with `rail == INTERNAL`, immediately credits `counterparty.account_id`.
- `HOLD` (money-out): reserves `amount` (reduces sender's `available_balance`; does **not** credit `INTERNAL` receiver yet).
- `DECLINE` (money-out): no balance change.
- Money-in (`SALARY_CREDIT`, `REMITTANCE_IN`): always credits `account_id`, **even if frozen**.
- `FREEZE`: permanent for the rest of the night; blocks all subsequent money-out events on that account at Step 2.

#### Decision Pipeline (Exact Order for Valid New Money Events)
1. **Money coming in**: Credit `amount`; return `APPROVE`, `["NONE"]`, `matched_rules: []`, `actions: []`. Skip Steps 2–7 (balance updated & response stored).
2. **Frozen account**: If `account_id` is frozen -> `DECLINE`, `["ACCOUNT_FROZEN"]`, `matched_rules: []`, `actions: []`. Store & return.
3. **Funds check**: If `available_balance < amount` -> `DECLINE`, `["INSUFFICIENT_FUNDS"]`, `matched_rules: []`, `actions: []`. Store & return.
4. **Rule engine**: Evaluate live ruleset against current event, built-in facts, and historical features.
5. **Hold capacity**: If Step 4 decision is `HOLD` and Dhaka calendar hour (`YYYY-MM-DD HH` of event `ts`) has already reached `hold_capacity_per_hour` final holds -> decision becomes `APPROVE`, `reason_codes` becomes `["HOLD_CAPACITY_EXCEEDED"]`, `matched_rules` stays unchanged. Capacity is never refunded on analyst resolution, and `HOLD` overridden at Step 5 does not consume capacity.
6. **Freeze check**: If final decision is `DECLINE` and **any matched `DECLINE` rule** has `"freeze": true` -> `actions = [{"type":"FREEZE","account_id":<account_id>}]` and account is marked frozen. Otherwise `actions = []`.
7. **Apply & store**: Apply monetary effect (debit/reserve/credit), consume hold capacity if final decision is `HOLD`, compute `balance_after`, store full response under `(session_id, seq)`, and return.

#### Analyst Verdicts (`ANALYST_VERDICT`, Step-by-Step in `seq` Order)
- Identifies earlier event by `ref_seq`.
- **Money effect**: Only if stored decision for `ref_seq` was `HOLD` and the hold is still open:
  - `FRAUD`: release reservation back to sender's `available_balance`.
  - `LEGIT`: capture reservation as final debit; if `ref_seq` was an `INTERNAL` `TRANSFER`, credit `counterparty.account_id`.
  - All other cases (not `HOLD`, already resolved, never processed/given up, future `seq`, or non-money event): no monetary effect.
- **Confirmed Fraudster**: If `verdict == FRAUD` and `ref_seq` was a processed `TRANSFER` (regardless of whether our decision was `APPROVE`, `HOLD`, or `DECLINE`), mark `counterparty.account_id` as `confirmed_fraud = true` for that session from then on.

---

### 2.6 Fraud Rule Compilation & Evaluation Requirements

- **Rule Structure**: Ruleset has `version`, `default {decision, reason}`, and `rules[]` (`id`, `priority`, `enabled`, `text`).
- **Sorting**: Skip `enabled == false`. Sort by `priority` ascending; tie-break by `id` in ascending Unicode code-point order.
- **Condition Tree**:
  - Leaf: `{"fact": keyword, "op": operator, "value": value}`
  - Combinators: `{"all": [...]}`, `{"any": [...]}`, `{"not": condition}`. Empty `all` is `true`; empty `any` is `false`.
- **Operators** (`Rule Language §1.4`):
  - `eq`, `neq`: Exact JSON type and value match (case-sensitive strings, no trimming; booleans != numbers).
  - `gt`, `gte`, `lt`, `lte`: Numeric comparison; fact must be a whole number (may exceed 32 bits -> 64-bit integer).
  - `in`, `not_in`: Element membership with strict types (empty array: `in` = `false`, `not_in` = `true`).
  - `contains_any`: Unicode NFC normalization + lower-casing on both sides, substring match against array of strings (empty array = `false`; empty-string element `""` matches any present string; non-string fact = `false`).
  - `is_missing`: `true` iff fact is missing or `null`.
  - **Missing/Type-Mismatch Rule**: Every operator except `is_missing` evaluates to **`false`** if the fact is missing, `null`, or of an incompatible type (including `neq` and `not_in`). Surrounding `not` flips `false` to `true`.
- **Built-in Facts (8 total)** (`Rule Language §1.5, §2`):
  - `account.balance`, `txn.hour` (Dhaka 0–23), `txn.geo_is_home`, `txn.amount_pct_of_monthly_avg` (`floor(amount * 100 / max(1, avg_monthly_out))`) — money-out events (`txn.geo_is_home` only if event carries `geo`).
  - `counterparty.is_new`, `counterparty.first_seen_days` (Dhaka calendar days), `counterparty.confirmed_fraud`, `counterparty.mins_since_beneficiary_add` (full mins floor) — `TRANSFER` only.
- **Historical Features (39 keyword entries / parameterized families)** (`Rule Language §1.6, §2`):
  - Computed over all valid, non-duplicate, already-processed events in the night (in `seq` order, whatever decision it got—including `HOLD`s later resolved by `ANALYST_VERDICT`—and regardless of which ruleset was live when they arrived).
  - Window `[t - W, t]` inclusive on both ends; minutes "since" rounded down (`floor`).
  - If current event lacks the feature's grouping key (`account_id`, `customer.id`, `card_id`, `device_id`, `counterparty.account_id`), feature is missing (`null`). Past events lacking the key never count.
  - **Only 6 features include the current event if it qualifies**: `f.agents_90m`, `f.card_max_120m`, `f.cp_senders_30m`, `f.out_sum_30m_inc`, `f.senders_15m`, `f.senders_to_cp_60m`. All other 33 features **exclude** the current event.

| Feature Keyword | Target Event Type(s) | Grouping Key | Filter / Metric | Window | Current Event Counts? | Empty Value |
| :--- | :--- | :--- | :--- | :--- | :---: | :---: |
| `f.agents_90m` | `MFS_CASHOUT` | `account_id` | Distinct `event.agent_id` | 90 m | **Yes** | `0` |
| `f.bills_20m` | `BILL_PAY` | `account_id` | Count | 20 m | No | `0` |
| `f.card_30m` | `CARD_TXN` | `card_id` | Count | 30 m | No | `0` |
| `f.card_cnt_5m` | `CARD_TXN` | `card_id` | Count | 5 m | No | `0` |
| `f.card_count_10m` | `CARD_TXN` | `card_id` | Count | 10 m | No | `0` |
| `f.card_max_120m` | `CARD_TXN` | `card_id` | Max `event.amount` | 120 m | **Yes** | `null` |
| `f.card_max_30m` | `CARD_TXN` | `card_id` | Max `event.amount` | 30 m | No | `null` |
| `f.card_txn_15m` | `CARD_TXN` | `card_id` | Count | 15 m | No | `0` |
| `f.cash_count_60m` | `MFS_CASHOUT` | `customer.id` | Count | 60 m | No | `0` |
| `f.cash_max_45m` | `MFS_CASHOUT` | `account_id` | Max `event.amount` | 45 m | No | `null` |
| `f.cashouts_10m` | `MFS_CASHOUT` | `account_id` | Count | 10 m | No | `0` |
| `f.cp_senders_30m` | `TRANSFER` | `counterparty.account_id` | Distinct `event.account_id` | 30 m | **Yes** | `0` |
| `f.cust_amt_60m` | `TRANSFER`, `LOGIN` | `customer.id` | Sum `event.amount` (skip if none) | 60 m | No | `0` |
| `f.dev_big_60m` | `TRANSFER`, `MFS_CASHOUT` | `device_id` | Count where `amount >= 10000` | 60 m | No | `0` |
| `f.dev_fail_30m` | `LOGIN` | `device_id` | Count where `success == false` | 30 m | No | `0` |
| `f.dev_people_60m` | `LOGIN`, `TRANSFER` | `device_id` | Distinct `event.customer.id` | 60 m | No | `0` |
| `f.devices_60m` | `LOGIN` | `customer.id` | Distinct `event.device_id` | 60 m | No | `0` |
| `f.failed_25m` | `LOGIN` | `customer.id` | Count where `success == false` | 25 m | No | `0` |
| `f.failed_logins_{N}m` (`N` in `20,30,45,60`) | `LOGIN` | `customer.id` | Count where `success == false` | `N` m | No | `0` |
| `f.last_memo` | `TRANSFER` | `account_id` | `event.memo` of latest earlier event | — | No | `null` |
| `f.last_out_memo` | `TRANSFER`, `MFS_CASHOUT` | `account_id` | `event.memo` of latest earlier event | — | No | `null` |
| `f.last_reset_method` | `PASSWORD_RESET` | `customer.id` | `event.method` of latest earlier event | — | No | `null` |
| `f.mins_since_device_change` | `DEVICE_CHANGE` | `customer.id` | Whole minutes (`floor`) since latest | — | No | `null` |
| `f.mins_since_fail` | `LOGIN` (`success == false`) | `customer.id` | Whole minutes (`floor`) since latest | — | No | `null` |
| `f.mins_since_login` | `LOGIN` (`success == true`) | `customer.id` | Whole minutes (`floor`) since latest | — | No | `null` |
| `f.mins_since_out` | `TRANSFER`, `MFS_CASHOUT`, `CARD_TXN`, `BILL_PAY` | `account_id` | Whole minutes (`floor`) since latest | — | No | `null` |
| `f.mins_since_reset` | `PASSWORD_RESET` | `customer.id` | Whole minutes (`floor`) since latest | — | No | `null` |
| `f.mins_since_sim_swap` | `SIM_SWAP` | `customer.id` | Whole minutes (`floor`) since latest | — | No | `null` |
| `f.new_device` | `DEVICE_CHANGE` | `customer.id` | `event.new_device_id` of latest earlier event | — | No | `null` |
| `f.out_cnt_60m` | `TRANSFER`, `MFS_CASHOUT`, `CARD_TXN`, `BILL_PAY` | `account_id` | Count | 60 m | No | `0` |
| `f.out_count_{N}m` (`N` in `10,15,20,25,30`) | `TRANSFER`, `MFS_CASHOUT`, `CARD_TXN`, `BILL_PAY` | `account_id` | Count | `N` m | No | `0` |
| `f.out_new_sum_90m` | `TRANSFER` | `account_id` | Sum `amount` where `counterparty.first_seen` missing/null | 90 m | No | `0` |
| `f.out_sum_30m_inc` | `TRANSFER`, `MFS_CASHOUT`, `CARD_TXN`, `BILL_PAY` | `account_id` | Sum `event.amount` | 30 m | **Yes** | `0` |
| `f.out_sum_{N}m` (`N` in `15,30,60,90`) | `TRANSFER`, `MFS_CASHOUT`, `CARD_TXN`, `BILL_PAY` | `account_id` | Sum `event.amount` | `N` m | No | `0` |
| `f.payers_60m` | `TRANSFER` | `counterparty.account_id` | Distinct `event.account_id` | 60 m | No | `0` |
| `f.senders_15m` | `TRANSFER` | `counterparty.account_id` | Distinct `event.account_id` | 15 m | **Yes** | `0` |
| `f.senders_to_cp_60m` | `TRANSFER` | `counterparty.account_id` | Distinct `event.account_id` | 60 m | **Yes** | `0` |
| `f.small_card_10m` | `CARD_TXN` | `card_id` | Count where `amount <= 100` | 10 m | No | `0` |
| `f.tr_max_60m` | `TRANSFER` | `account_id` | Max `event.amount` | 60 m | No | `null` |

- **Spoken English Conventions (`Rule Language §1.7`)**:
  - Strict wording conventions for names (meaning-based, never code names), digits (exact integers, no abbreviations), double-quoted open text (Bangla/Banglish/English preserved), enum plain phrases, explicit type prefixes (`"the number 1"`, `"the string \"7000\""`), unambiguous boundary phrases (`"X or more"`, `"at least X"`, `"more than X"`, `"less than X"`, `"no more than X"`, `"X or less"`), `"is not equal to"` / `"is something other than"` (`neq`), `"it is not the case that ..."` (`not`), `"is missing or null"` (`is_missing`), `"is one of"` / `"is none of"` / `"contains any of these, ignoring case:"`, explicit grouping (`"both ... and ..."`, `"either ... or ..."`, `"all of these:"`, `"any one of these:"`, `"N things:"`), and mandatory complete outcome + stop/continue phrases.
  - Unknown concepts not in Keyword Table map to a missing fact placeholder rather than failing compilation (`Rule Language §1, §1.6 item 5`).

---

## 3. Non-Functional Requirements & Constraints

| Requirement | Specification | Enforcement |
| :--- | :--- | :--- |
| **Health Readiness** | `GET /health` returns `200` within **90 s** of first call. | Enforced |
| **Per-Request Timeout** | Every `POST /decide` answered within **8 s** (including gap wait & compilation). | Enforced |
| **Gap Timeout** | `config.gap_timeout_ms` = **1500 ms** in every night. | Protocol Timing |
| **Out-of-Order Stagger** | Stagger inside an OOO wave <= **100 ms**; dropped event late copy >= **4 s** after slot given up. | Protocol Timing |
| **Concurrency** | Multiple concurrent nights; rush hour bursts up to **~30 requests**. | Information |
| **Uptime** | Continuous availability over **48-hour evaluation window** (10 Dec 10:00 PM – 12 Dec 10:00 PM BST). | Enforced |
| **Numeric Precision** | Numbers in rulesets and numeric facts may exceed 32-bit integers (`64-bit BIGINT` required). | Rule Language §1.4 |
| **Determinism** | Exact same responses for the same night; no LLM non-determinism in rule evaluation. | Problem Statement §02 |

---

## 4. Hackathon Scoring Criteria (Problem Statement §11)

Total = **100 marks** across 9 dimensions (`marks * (passed_checks / total_checks)` per dimension), plus **Taka Saved** tiebreaker:

| Dimension | Marks |
| :--- | :---: |
| Facts & features | 18 |
| Rule engine | 14 |
| Concurrency | 12 |
| Out-of-order handling | 12 |
| Consequences (Taka) | 12 |
| Ledger | 10 |
| Idempotency | 9 |
| Validation | 7 |
| Isolation | 6 |
| **Total** | **100** |

**Taka Saved Formula** (per fraud night):
$$\text{Saved} = \text{Taka of fraud held or declined} - 1.5 \times \text{Taka of legitimate payments held or declined}$$
Consequence marks = average over fraud nights of $\text{clamp}(\text{Saved}_{\text{you}} / \text{Saved}_{\text{correct}}, 0, 1) \times 12$.
Ranking order: (1) Total score, (2) Total Taka saved, (3) Explanation video.

---

## 5. Ambiguities, Edge Cases & Risks (Open Questions)

The following items are either unspecified or subtly worded in the official PDFs and should be clarified or handled defensively:

1. **Multi-Match Decision Precedence & `reason_codes` Aggregation (`stop: false`)**:
   - When an earlier matching rule has `"stop": false` and a subsequent rule also matches, the spec states `matched_rules` lists IDs in evaluation order and Step 6 says *"The final decision is DECLINE and any matched DECLINE rule has `freeze: true`"*, but it does **not** explicitly specify how conflicting decisions across multiple matched rules resolve (severity precedence `DECLINE > HOLD > APPROVE` vs. last-match-wins vs. first-match-wins), nor whether `reason_codes` deduplicates repeated reasons or strips `"NONE"` when a fraud family reason is also matched.
2. **Rules referencing concepts NOT in the Keyword Table vs. `422 COMPILATION_FAILED`**:
   - `Rule Language §1`: *"A rule may, on purpose, mention something the keyword table does not define."* And `§1.6 item 5`: *"A rule that mentions something the table does not define (a risk score, a count over a window the table doesn't have) reads a missing fact. Never compute it yourself."* And `PS §8.2`: *"Names that are not in the keyword table are not graded: echo them as null or leave them out."*
   - **Risk**: A naive parser that throws `422 COMPILATION_FAILED` when encountering an unknown metric phrase (e.g. `"the customer's risk score"` or `"transfers in the last 5 minutes"`) will **fail**! The compiler must recognize unknown/unsupported fact phrases and compile them into a missing-fact leaf (returning `null`) rather than failing with `422`.
3. **`SESSION_START` `422` `default` Ruleset**:
   - `Rule Language §1.8` states: *"After a failed `SESSION_START` the night exists with its config and accounts but no rules: every event that reaches the rule engine gets the ruleset's default."* Since `default` arrives as JSON (outside English `text`), even if English compilation fails, we must still extract and store `config.rules.default` (and fall back to `APPROVE`/`NONE` if absent).
4. **Consecutive Dropped Events vs. 8-Second HTTP Timeout**:
   - If a night drops $k$ consecutive events before an arriving event (e.g., `seq = 4..8` dropped and `seq = 9` arrives), waiting `1500 ms` per missing slot sequentially would take $k \times 1500\text{ ms}$, which exceeds the `8000 ms` HTTP timeout if $k \ge 6$. We need to confirm whether gap timeouts apply sequentially per missing slot or concurrently from the earliest missing slot's waiter arrival.
5. **Duplicate `ANALYST_VERDICT` on Non-Money or Future Events / Unknown `ref_seq`**:
   - Confirmed in §10.4 that `ANALYST_VERDICT` with `ref_seq` pointing to a future/given-up/non-HOLD event has no money effect, and `verdict == FRAUD` on a processed `TRANSFER` sets `confirmed_fraud = true` regardless of decision. Edge case: what if `ref_seq <= 0` or `ref_seq >= current.seq`? Should it return `200 ACK` (with no money effect, since §10.4 explicitly mentions *"is still in the future"*) rather than `400 INVALID_FIELD`? Yes — §10.4 proves `ref_seq` in the future is valid (`200 ACK` with no effect), not `400`.
6. **Out-of-Order `RULES_UPDATE` Interaction**:
   - If `RULES_UPDATE` (`seq = 5`) arrives before `seq = 4`, `seq = 5` must wait for `seq = 4` so `seq = 4` is evaluated under the old ruleset (`R-1`), not `R-2`. Strict `seq`-order execution handles this automatically.
7. **Schema Validation on `received_at` and Unused Fields**:
   - `PS §7.2` says *"No rule and no pipeline step uses `received_at`"*, while `§8.4` lists `"malformed timestamp"` under `400 INVALID_FIELD`. Validating both `ts` and `received_at` timestamps for valid format (`YYYY-MM-DDTHH:MM:SS+06:00`) protects against `INVALID_FIELD` test cases on either timestamp.
8. **Payload Equality Definition for `409 PAYLOAD_MISMATCH`**:
   - Does `"different payload"` mean byte-for-byte JSON difference (key ordering / whitespace) or semantic JSON equality (e.g., extra whitespace or reordered JSON object keys)? Canonical JSON normalization (recursive key-sorted comparison) avoids false positives on formatting while catching any value/field difference.
