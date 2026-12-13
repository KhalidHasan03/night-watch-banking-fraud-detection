# 07 — Test Strategy

---

## 1. Alignment with Hackathon Scoring Dimensions

Every test suite directly targets the 9 graded dimensions (`Problem Statement §11`):

| Scoring Dimension (Marks) | Primary Test Suite |
| :--- | :--- |
| **Facts & features (18)** | Unit & DB Integration tests for all 8 built-in facts and 39 `f.*` features + boundary windows |
| **Rule engine (14)** | Compiler + Evaluator unit tests (`§1.7` variations, priorities, ties, `stop`, strict types, NFC `contains_any`) |
| **Concurrency (12)** | Multi-client concurrent HTTP burst tests (30 simultaneous requests on 1 account + multi-session) |
| **Out-of-order handling (12)** | OOO wave tests (`[4,3]`, `[5,3,4]`), `gap_timeout_ms` skip, `>= 4 s` late copy -> `409 STALE_SEQ` |
| **Consequences / Taka (12)** | End-to-end fraud scenario tests verifying exact rule enforcement without over/under-blocking |
| **Ledger (10)** | Financial pipeline tests (credits, debits, holds, freezes, `INTERNAL` transfers, `ANALYST_VERDICT`, hourly hold cap) |
| **Idempotency (9)** | Duplicate delivery tests (post-commit, mid-flight, post-`RULES_UPDATE`, `422` replay, `409 PAYLOAD_MISMATCH`) |
| **Validation (7)** | Schema & error-code matrix covering all six `400` codes and confirming `400` mutates no state |
| **Isolation (6)** | Multi-session interleaved tests verifying zero state leakage across `session_id`s |

---

## 2. Unit Tests

### 2.1 Validation (`EventValidator`)
- `MALFORMED_JSON`: truncated JSON, empty body, JSON array `[]`, JSON string `"hi"`.
- `MISSING_FIELD`: missing each envelope key, missing type-specific keys, `null` on required field vs. allowed `memo: null` / absent `memo` and `counterparty.first_seen: null` (key present vs key absent -> `MISSING_FIELD`).
- `INVALID_FIELD`: `amount <= 0`, float `amount: 10.5`, `seq <= 0`, invalid `ts` / `received_at` timezone or calendar date (e.g. `2026-02-30`), unknown `rail` / `segment` / `age_band` / `entry_mode` / `verdict`.
- `UNKNOWN_TYPE`: unknown event `type`.
- Extra unlisted fields on any event: accepted and ignored cleanly.

### 2.2 English Rule Compiler (`RuleCompiler`)
- **Night 0 rules (`R-1`, `R-2`)**: Assert compiled AST matches `Rule Language §1.7` golden JSON output field-for-field.
- **Wording variations**: Condition-first vs. outcome-first, `"X or more"` vs `"at least X"`, `"no more than X"` vs `"X or less"`, `"both ... and ..."`, `"either ... or ..."`, `"all of these:"`, `"any one of these:"`, `"three things:"`, `"it is not the case that ..."`, empty `all` / `any` / `in` / `not_in` lists.
- **Quoting & Unicode**: Double-quoted Bangla, Banglish, mixed-case, and whitespace literals preserved byte-for-byte.
- **Typed literals**: `"the number 1"`, `"the string \"7000\""`, 64-bit integers (`> 2^32`).
- **Unsupported concepts**: Rule referencing `"risk score"` or undefined window compiles without `422` into an ungraded missing-fact leaf.
- **True compilation failures (`422`)**: Unbalanced grouping, missing outcome/stop phrase -> throws `CompilationException`.

### 2.3 Operators, Built-in Facts & Features
- **Operators**:
  - `eq`/`neq`: `true === 1` -> `false` (even for `neq`!); missing fact -> `false`; `"Abc"` vs `"abc"` -> `false`.
  - `gt`/`gte`/`lt`/`lte`: missing or boolean fact -> `false`; 64-bit integers (`5000000000 > 3000000000`).
  - `contains_any`: Unicode NFC vs NFD equivalence (e.g., decomposed Bangla/accented chars), case-insensitive matching, `""` element matching any non-null string, non-string fact -> `false`.
  - `is_missing`: `true` for absent or `null`, `false` for `""`, `0`, `false`.
- **Built-in facts**: Dhaka hour `0..23` around midnight (`23:59:59+06:00` vs `00:00:00+06:00`), `txn.amount_pct_of_monthly_avg` when `avg_monthly_out == 0` (`max(1, 0)`), `counterparty.first_seen_days` across calendar boundaries in `+06:00`, `txn.geo_is_home` missing on `CARD_TXN`/`BILL_PAY`.
- **Features**: Every single one of the 39 `f.*` entries tested for:
  - Exact boundary `[t - W*60, t]` inclusive at `t - W*60` and excluded at `t - W*60 - 1`.
  - Current-event inclusion vs exclusion (`f.agents_90m`, `f.card_max_120m`, `f.cp_senders_30m`, `f.out_sum_30m_inc`, `f.senders_15m`, `f.senders_to_cp_60m`).
  - Missing entity key -> `null` (not `0`).
  - `f.last_memo` / `f.last_out_memo` returning `null` if latest transfer had `memo: null` even if an older transfer had a memo.

---

## 3. Integration Tests (DB + Pipeline)

1. **Decision Pipeline Steps 1–7**:
   - Money-in into frozen account -> `APPROVE`, balance credited.
   - Frozen account money-out -> `DECLINE` `["ACCOUNT_FROZEN"]`, no rule evaluation (`facts` omitted/`{}`).
   - Insufficient funds -> `DECLINE` `["INSUFFICIENT_FUNDS"]`.
   - Hold capacity exhaustion -> Rule says `HOLD`, Step 5 flips to `APPROVE` `["HOLD_CAPACITY_EXCEEDED"]`, `matched_rules` preserved, capacity NOT consumed; `HOLD` capacity in hour `23` independent of hour `00`; analyst resolution does NOT restore capacity.
   - Freeze action (`"freeze": true` on matched `DECLINE` rule) -> `actions: [{"type":"FREEZE","account_id":...}]`, subsequent money-out fails at Step 2.
2. **Analyst Verdicts**:
   - `HOLD` -> `FRAUD` releases sender balance; `HOLD` -> `LEGIT` captures debit and credits `INTERNAL` receiver.
   - `ANALYST_VERDICT` (`FRAUD`) on an `APPROVE`d or `DECLINE`d `TRANSFER` still sets `counterparty.confirmed_fraud = true` for subsequent transfers to that payee.
   - `ANALYST_VERDICT` pointing to non-HOLD, already-resolved, missing, or future `ref_seq` -> `200 ACK` with zero money effect.
3. **`RULES_UPDATE` & `422` Semantics**:
   - Mid-night `RULES_UPDATE` makes new feature read all earlier events from before the update.
   - Failed `SESSION_START` (`422`) initializes session with `default` rule only; failed `RULES_UPDATE` (`422`) keeps prior ruleset active; both consume their `seq`.
4. **Session Isolation**:
   - Run two concurrent sessions with identical `account_id` (`A-113`), `customer.id` (`C-113`), and `counterparty.account_id` (`X-771`). Freeze `A-113` and mark `X-771` confirmed fraud in Session 1; assert Session 2 remains unfrozen, unflagged, and with independent balances and history.

---

## 4. Concurrency, Idempotency & Out-of-Order Tests (Real HTTP)

All concurrency, OOO, and idempotency tests must execute over **real concurrent HTTP requests** (e.g., Guzzle async pool / ReactPHP / multi-process Python `asyncio` test harness) against the running Laravel server + MySQL 8:

### 4.1 Concurrency Tests
- **Same-Account Rush Burst**: Send `30` concurrent `TRANSFER` requests for `A-113` (opening balance `100,000`, each `10,000`) simultaneously:
  - Assert first 10 valid `seq`s succeed (or hold) and remaining 20 decline with `INSUFFICIENT_FUNDS`.
  - Assert final `available_balance >= 0`, zero negative balances, zero unhandled `500` errors or unresolved deadlocks, and all 30 responses return `< 8 s`.
- **Multi-Night Parallel Rush**: Run 5 simultaneous sessions (`30` requests each = `150` concurrent requests), verifying all responses return `< 8 s` and zero cross-session interference.
- **Process Restart / Stale Lease Recovery**: Simulate an in-flight `WAITING` row at `seq == next_expected_seq` whose `lease_expires_at_ms` expired (worker crash simulation), then send a duplicate delivery or subsequent event and assert clean recovery without deadlock or stuck cursor.

### 4.2 Idempotency Tests
- Resend `seq = 6` (`HOLD` / `balance_after = 65000`) **after** `RULES_UPDATE` (`seq = 7`) and **after** `SALARY_CREDIT` (`seq = 8`): assert exact original `seq = 6` JSON response (`balance_after: 65000`, old `facts`, old `matched_rules`) is returned.
- Send two **simultaneous** identical requests for `seq = 4` while `seq = 3` is missing (coalescing test): assert both return identical `200` once `seq = 3` arrives or times out.
- Send same `seq` with modified `amount` or reordered/changed field -> `409 PAYLOAD_MISMATCH`.
- Send invalid `400` request at `seq = 3`, then send valid `seq = 3` -> valid `seq = 3` succeeds (`400` did not take `seq = 3`'s turn).

### 4.3 Out-of-Order & Dropped Event Tests
- **OOO Wave (`[4, 3]`, `[6, 4, 5, 3]`)**: Send higher `seq`s at `t = 0 ms`, send `seq = 3` at `t = 80 ms`. Assert all execute in strict `seq` order and complete well within `< 8 s` (without triggering the `1500 ms` gap timeout).
- **Dropped Event + Late Arrival**: Send `seq = 4` when `seq = 3` is missing. Assert `seq = 4` completes shortly after `1500 ms` (`gap_timeout_ms`). Send `seq = 3` at `t = 5600 ms` (`>= 4 s` after slot given up) -> assert `409 STALE_SEQ`.
- **Consecutive Dropped Events**: Test `seq = 5` arriving when `seq = 3, 4` are both missing, verifying behavior completes within `< 8 s` and late copies receive `409 STALE_SEQ`.
- **OOO `RULES_UPDATE`**: Send `RULES_UPDATE` (`seq = 5`) before `TRANSFER` (`seq = 4`); assert `seq = 4` is evaluated under `R-1`, not `R-2`.

---

## 5. Night 0 JSON Validation Strategy

Build an automated test runner (`tests/Feature/Night0ReplayTest.php` or external HTTP test script) that reads [Night_Watch_Night_0.json](file:///e:/Night-Watch/docs/Night_Watch_Night_0.json) **without hardcoding any expected output**:

1. Reset test database, start `GET /health` check (`200 {"status":"ok"}`).
2. Iterate `deliveries` in exact file order:
   - Dispatch `seq` items sequentially; for contiguous `wave: "ooo"` blocks (`block: 0` containing `seq 4` then `seq 3`), send concurrently with a `50 ms` stagger (matching the `<= 100 ms` spec) so `seq 4` arrives first and blocks until `seq 3` arrives.
3. For every delivery, assert:
   - Exact HTTP `status` (`200`).
   - Exact match on `decision`, `reason_codes` (ordered), `matched_rules` (ordered), `actions`, `balance_after` (when present), and every key/value in `facts` (when present, and assert `event.*` fields are NOT inside `facts`).
   - Presence of non-empty `explanation` on money events (`seq = 6`).
4. **Extended Night 0 Permutations** (separate test cases):
   - Replay `seq = 6` again at the end -> exact idempotent match.
   - Replay `seq = 6` with altered `amount` -> `409 PAYLOAD_MISMATCH`.
   - Replay Night 0 with `seq = 3` omitted -> `seq = 4` waits `~1.5 s` and proceeds; late `seq = 3` at `+4 s` gets `409 STALE_SEQ`.
