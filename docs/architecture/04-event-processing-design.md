# 04 — Event Processing, Sequencing & Concurrency Design

---

## 1. Event Lifecycle State Machine

Every incoming `POST /decide` request passes through stateless validation first, then enters the per-session sequencer state machine tracked in `session_events(session_id, seq)`:

```mermaid
stateDiagram-v2
    [*] --> StatelessValidation
    StatelessValidation --> Rejected400: Invalid JSON, missing/invalid field, unknown type/session/account
    StatelessValidation --> SeqLookup: Validated

    SeqLookup --> ReplayCached: Exists COMPLETED / FAILED_COMPILATION & same hash
    SeqLookup --> Rejected409Mismatch: Exists & different hash
    SeqLookup --> Rejected409Stale: Exists GIVEN_UP or seq < next_expected_seq
    SeqLookup --> CoalesceWait: Exists WAITING & same hash (concurrent duplicate)
    SeqLookup --> RegisteredWaiting: New seq >= next_expected_seq

    CoalesceWait --> ReplayCached: First delivery commits

    RegisteredWaiting --> WaitingForTurn: seq > next_expected_seq
    RegisteredWaiting --> ExecutingInTx: seq == next_expected_seq
    WaitingForTurn --> ExecutingInTx: Predecessors complete OR gap_timeout_ms expires
    ExecutingInTx --> COMPLETED: Valid event / money pipeline / ACK
    ExecutingInTx --> FAILED_COMPILATION: 422 on SESSION_START or RULES_UPDATE
    GIVEN_UP_Slot --> Rejected409Stale: Late copy arrives (>= 4s later)
```

### Critical State Invariants
1. **Invalid (`400`) events never touch `session_events`**: They do not reserve `seq`, mutate balances, or block higher `seq`s (`Problem Statement §8.4`).
2. **`422 COMPILATION_FAILED` DOES take its `seq`'s turn**: Recorded as `FAILED_COMPILATION` with cached `http_status = 422` and `{"error":"COMPILATION_FAILED"}`, and advances `next_expected_seq` (`Rule Language §1.8`).
3. **No DB transaction or row lock is ever held while waiting** for an out-of-order predecessor or concurrent duplicate.

---

## 2. Validation Order (`400` Errors)

Each invalid test event has exactly one problem (`Problem Statement §8.4`). Running checks in a deterministic order prevents false error masking:

1. **JSON Syntax & Object Check**: Body must decode to a JSON associative object (not scalar, array, or syntax error) -> else `400 MALFORMED_JSON`.
2. **Envelope Core Fields**: `session_id` (non-empty string), `seq` (integer `>= 1`), `type` (non-empty string), `ts` & `received_at` (non-null strings matching `YYYY-MM-DDTHH:MM:SS+06:00` and valid calendar/clock values) -> `400 MISSING_FIELD` / `400 INVALID_FIELD`.
3. **Event Type Check**: `type` must be one of the 15 official types -> else `400 UNKNOWN_TYPE`.
4. **Session Existence Check**:
   - If `type != SESSION_START`: query `night_sessions` by `session_id`. Missing -> `400 UNKNOWN_SESSION`.
5. **Type-Specific Schema Validation**:
   - Validate all required fields for `type` (including nested `customer`, `counterparty`, `beneficiary`, `merchant`, `config`), allowing `memo` to be absent/null and `counterparty.first_seen` key to be present with `null` or `YYYY-MM-DD` -> `400 MISSING_FIELD` / `400 INVALID_FIELD`.
   - Validate positive integer `amount > 0`, valid enums (`rail`, `segment`, `age_band`, `entry_mode`, `verdict`), integer `ref_seq >= 1`, boolean `success`.
6. **Account Existence Check** (for money events):
   - Verify `account_id` exists in `session_accounts` for `session_id` -> else `400 UNKNOWN_ACCOUNT`.
   - For `TRANSFER` with `rail == INTERNAL`, verify `counterparty.account_id` also exists in `session_accounts` -> else `400 UNKNOWN_ACCOUNT`.

---

## 3. Idempotency & Concurrent Duplicate Coalescing

### 3.1 Canonical Payload Hashing
To detect `409 PAYLOAD_MISMATCH` without false positives from whitespace or JSON key ordering:
- Recursively sort all JSON object keys lexicographically (`ksort` preserving array element order).
- Encode with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` and compute `hash('sha256', $canonicalJson)`.
- Store as `payload_hash` (`CHAR(64)`).

### 3.2 Registration & Duplicate Paths
1. **Fast Lookup**: Read `session_events` for `(session_id, seq)`.
   - If `status IN ('COMPLETED', 'FAILED_COMPILATION')`:
     - If `payload_hash !== $hash` -> return `409 PAYLOAD_MISMATCH`.
     - Else -> return exact cached `http_status` and `response_json` immediately (even if ruleset or balances changed since).
   - If `status === 'GIVEN_UP'` -> return `409 STALE_SEQ`.
   - If `status === 'WAITING'`:
     - If `payload_hash !== $hash` -> return `409 PAYLOAD_MISMATCH`.
     - Else -> **Coalesce**: wait on wakeup signal until `status` transitions to `COMPLETED`/`FAILED_COMPILATION`, then replay the cached response.
2. **Atomic Registration (`seq` not yet in `session_events`)**:
   - If `type === 'SESSION_START'`: handle `night_sessions` creation atomically (if `SESSION_START` already ran, duplicate check above handles replay or `409 PAYLOAD_MISMATCH`).
   - Otherwise, check `next_expected_seq` from `night_sessions`: if `seq < next_expected_seq`, return `409 STALE_SEQ`.
   - Execute `INSERT INTO session_events (session_id, seq, ..., status='WAITING', first_seen_at_ms=...)`.
   - If `DuplicateKeyException` (`SQLSTATE 23000`) occurs due to two identical/conflicting deliveries racing at the same microsecond, re-run Step 1 (`Fast Lookup`).

---

## 4. Sequence Management & Out-of-Order Handling

### 4.1 In-Order Fast Path
When `seq == next_expected_seq`:
- No waiting is needed. The request immediately enters the atomic per-session transaction (`Section 5`), executes, advances `next_expected_seq` to `seq + 1` (plus any immediately contiguous `WAITING` events? See §4.3), commits, and signals waiting requests.

### 4.2 Out-of-Order Wait & Gap Timeout (`gap_timeout_ms = 1500 ms`)
Suppose `next_expected_seq == 3`, and `seq == 4` arrives at `t = 0 ms`:
1. `seq == 4` inserts itself into `session_events` with `status = 'WAITING'` and `first_seen_at_ms = now_ms()`.
2. `seq == 4` computes the **head-of-line gap deadline**:
   - Find the smallest `seq` in `session_events` with `status = 'WAITING'` (`min_waiting_seq`, here `4`).
   - All missing slots in `[next_expected_seq, min_waiting_seq - 1]` are blocked waiting since `min_waiting_seq.first_seen_at_ms`.
   - Therefore, the missing slot `next_expected_seq` (`3`) expires at `deadline_ms = min_waiting_seq.first_seen_at_ms + config.gap_timeout_ms` (`1500 ms`).
3. **Case A — Missing event arrives in time** (e.g., `seq == 3` arrives at `t = 80 ms`, typical OOO wave stagger `<= 100 ms`):
   - `seq == 3` processes immediately, updates `next_expected_seq = 4`, commits, and broadcasts wakeup for `session_id`.
   - `seq == 4` wakes up immediately, sees `next_expected_seq == 4`, acquires the session lock, processes `seq == 4`, advances `next_expected_seq = 5`, commits, and returns `200`.
4. **Case B — Missing event is dropped**:
   - At `t >= deadline_ms` (`1500 ms`), the waking thread for `seq == 4` acquires the `night_sessions` `FOR UPDATE` lock, confirms `next_expected_seq == 3` still has no `session_events` row, and **gives up** slot `3`:
     - Inserts `session_events(session_id, seq=3, event_type='MISSING', status='GIVEN_UP', payload_hash='')` (`INSERT IGNORE` in case `3` arrived at the exact boundary).
     - If `seq == 3` actually arrived before lock acquisition (`COMPLETED`), advances normally; otherwise advances `next_expected_seq` to `4`!
   - `seq == 4` now matches `next_expected_seq == 4`, processes in the same transaction, advances `next_expected_seq` to `5`, commits, and wakes `seq >= 5`!
   - When a late copy of `seq == 3` arrives `>= 4 s` later, it hits `status = 'GIVEN_UP'` (and `seq < next_expected_seq`) -> returns `409 STALE_SEQ`.

### 4.3 Multi-Gap & Burst Considerations
- **Stalled Head-of-Line Protection**: Any waiter whose `now_ms >= min_waiting_seq.first_seen_at_ms + gap_timeout_ms` acquires the `night_sessions` `FOR UPDATE` lock and advances past the timed-out missing gap. Using the earliest waiting event's `first_seen_at_ms` guarantees deterministic, monotonic gap expiration.
- **8-Second Request Budget**: Since `gap_timeout_ms = 1500 ms` and OOO stagger `<= 100 ms`, single dropped events resolve just after `1.5 s`, leaving `~6.5 s` of the `8 s` HTTP timeout budget for execution and network latency.
- **Each Request Processes Only Its Own `seq`**: Request `seq = 4` executes `seq = 4` and returns its own HTTP response; `seq = 5` executes separately in its own transaction, avoiding holding one HTTP response hostage to subsequent events.

### 4.4 Wakeup Mechanism (PHP-FPM Polling vs. Optional Redis / Octane)
- **Zero DB Locks While Waiting**: No `DB::transaction()` or row lock is ever held during gap waiting or duplicate coalescing.
- **Default PHP-FPM + MySQL 8 (No Redis Required)**: Waiting requests sleep in short jittered intervals (`25–40 ms`) and issue a lightweight primary-key lookup (`SELECT next_expected_seq FROM night_sessions WHERE session_id = ?`). If MySQL `max_connections` is tight on small shared hosting, call `DB::disconnect()` while sleeping or only connect on poll ticks.
- **Optional Redis / Octane Upgrade**: If deployed with Redis (`BLPOP`/PubSub per `session_id`) or Laravel Octane + OpenSwoole (`Swoole\Coroutine\Channel`), waiting requests wake upon commit signal without polling MySQL.

---

## 5. Concurrency Control, Transactions & Locking Strategy

### 5.1 Rush-Hour Burst Serialization (Up to ~30 Concurrent Requests)
During a rush hour, ~30 requests for the same account or same session may hit `/decide` simultaneously:
- **Across different sessions**: Zero shared locks. Session `S-014` and Session `S-015` execute completely independently in parallel.
- **Within one session**:
  - Step 1 (Stateless Validation) and Step 2 (Payload Hash & Duplicate Check) run concurrently without locking `night_sessions`.
  - Only the **turn-execution phase** (`seq == next_expected_seq`) runs inside `DB::transaction()` acquiring `SELECT * FROM night_sessions WHERE session_id = ? FOR UPDATE`.
  - Inside that single transaction:
    1. Re-check `next_expected_seq` (if `seq < next_expected_seq`, rollback and return `409 STALE_SEQ`; if `seq > next_expected_seq`, rollback and continue waiting).
    2. Compute built-in facts & required `f.*` features (reading committed `session_accounts`, `confirmed_fraud_counterparties`, and `session_events` with `status = 'COMPLETED' AND seq < ?`).
    3. Evaluate rules / apply ledger changes / update `account_holds` / update `hold_hour_usage` / insert `ledger_entries`.
    4. Update `session_events` (`status = 'COMPLETED'`, `http_status = 200`, `response_json = ...`) and `night_sessions.next_expected_seq = seq + 1`.
    5. `COMMIT`.

### 5.2 Locking Order & Deadlock Mitigation
- Every mutating transaction acquires locks in a **strict canonical order**:
  1. `night_sessions` (`FOR UPDATE`) — single root row per session serializes all state mutations within that `session_id`.
  2. `session_accounts` (for `INTERNAL` transfers updating two accounts, lock in ascending `account_id` order via `ORDER BY account_id ASC FOR UPDATE`).
  3. `hold_hour_usage` (`INSERT ... ON DUPLICATE KEY UPDATE` or row update).
  4. `account_holds`, `confirmed_fraud_counterparties`, `ledger_entries`, `session_events`.
- **Gap-Lock & Transient Deadlock Safety**: Even with a single-writer root lock on `night_sessions`, concurrent `INSERT INTO session_events` (registration outside the transaction) and `UPDATE session_events` (inside the transaction) could encounter InnoDB next-key/gap locks if not handled carefully. Setting `innodb_lock_wait_timeout = 5` and wrapping turn-execution transactions in a bounded retry helper (up to 3 retries on transient InnoDB `SQLSTATE 40001` / error `1213` deadlock) ensures bursts recover cleanly, subject to verification in the concurrency test suite (`07-test-strategy.md`).

### 5.3 Process Restart Recovery (48-Hour Evaluation Window)
If a worker or web container restarts mid-evaluation:
1. **Durable State in MySQL**: All session balances, freezes, open holds, rulesets, `next_expected_seq`, and cached responses are persisted in MySQL 8 InnoDB, so restarted workers immediately resume active sessions from DB state.
2. **Process Supervision**: Run PHP-FPM/Nginx (or Octane) under `systemd`/`supervisord` with automatic restart and `GET /health` readiness check.
3. **In-Flight Crash Recovery (`lease_expires_at_ms`)**: When a worker acquires execution for `seq == next_expected_seq`, it sets a short lease (`lease_expires_at_ms = now_ms + 3000`) on `session_events`. If that worker crashes mid-request before committing, MySQL rolls back the open transaction automatically, and either a retry/duplicate delivery or a subsequent waiter seeing `lease_expires_at_ms < now_ms` can safely take over or skip after `gap_timeout_ms`.

---

## 6. Night 0 (`S-014`) Execution Trace

Walking [Night_Watch_Night_0.json](file:///e:/Night-Watch/docs/Night_Watch_Night_0.json) through this design:
1. `seq = 1` (`SESSION_START`): Creates `night_sessions('S-014', next_expected_seq=1)`, inserts `A-113` (`80000`), compiles `R-1` (`R-ATO-02`), sets `next_expected_seq = 2`, returns `200 ACK`.
2. `seq = 2` (`LOGIN`, `success=false`, `22:40:00`): `seq == 2` matches cursor, stores `COMPLETED`, advances `next_expected_seq = 3`, returns `200 ACK`.
3. `seq = 4` (`SIM_SWAP`, `23:05:00`) arrives **first** in OOO wave `block 0`:
   - `4 > next_expected_seq (3)` -> registers `WAITING` at `first_seen_at_ms = t0`, waits up to `1500 ms` without holding any DB lock.
4. `seq = 3` (`LOGIN`, `success=false`, `23:03:00`) arrives within `<= 100 ms`:
   - `3 == next_expected_seq (3)` -> commits `COMPLETED`, advances `next_expected_seq = 4`.
   - `seq = 4` observes `next_expected_seq == 4`, commits `COMPLETED`, advances `next_expected_seq = 5`, returns `200 ACK`.
5. `seq = 5` (`RULES_UPDATE`, `R-2`): Compiles `R-ATO-02` and `R-ATO-03`, computes `required_facts = ["f.mins_since_sim_swap", "counterparty.is_new", "f.out_count_10m", "f.failed_logins_45m"]`, updates `active_ruleset_id`, advances `next_expected_seq = 6`, returns `200 ACK`.
6. `seq = 6` (`TRANSFER`, `15000`, `23:20:00`):
   - Step 1–3: Money-out, `A-113` not frozen, `80000 >= 15000`.
   - Step 4: Computes all 4 required facts (`f.mins_since_sim_swap=15`, `counterparty.is_new=true`, `f.out_count_10m=0`, `f.failed_logins_45m=2` because `23:20 - 45m = 22:35` includes both `seq=2` at `22:40` and `seq=3` at `23:03`). `R-ATO-02` does not match (`15000 < 50000` and `0 < 1`); `R-ATO-03` matches -> `HOLD`, `ACCOUNT_TAKEOVER`, `stop=false`.
   - Step 5–7: Capacity `0 < 5` -> reserves `15000`, `used_count = 1`, `balance_after = 65000`, stores exact response, returns `200`.
7. `seq = 7` (`SESSION_END`): Marks session `ENDED`, returns `200 ACK`.
