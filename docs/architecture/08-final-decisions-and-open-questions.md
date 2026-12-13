# 08 — Final Decisions and Open Questions

---

## 1. Final Technology Recommendation

- **Application Stack**: **PHP 8.2+ (64-bit)** + **Laravel 12** + **MySQL 8 (InnoDB)**.
- **Runtime Mode**: **PHP-FPM** (with OPcache enabled, Query Builder/PDO in the hot path, and `pm.max_children` sized from measured worker RSS and hosting RAM budget, validated via load testing) as the baseline production runtime, with **Laravel Octane (FrankenPHP or Swoole)** kept as an **optional** performance/memory upgrade rather than a hard requirement.
- **Redis**: **Optional** (not mandatory). Standard MySQL 8 primary-key polling at `25–40 ms` jittered intervals handles ~30 concurrent `1500 ms` gap waits without external broker complexity unless constrained by tight managed-DB `max_connections`.
- **Rule Compilation**: Pure-PHP deterministic compiler (`RuleCompiler`) running in-process—no external AI/LLM API calls on the live `/decide` path.

---

## 2. Runtime and Hosting Trade-Offs

### 2.1 PHP-FPM vs. Laravel Octane (~30 Concurrent Requests & `1500 ms` Gap Waits)

| Aspect | PHP-FPM + MySQL 8 (Baseline) | Laravel Octane — FrankenPHP Worker | Laravel Octane — OpenSwoole/Swoole |
| :--- | :--- | :--- | :--- |
| **Gap Wait Handling** | 1 FPM worker process held per waiting request; polls `night_sessions.next_expected_seq` every `25–40 ms` without holding any transaction or row lock. | 1 worker thread held per waiting request (same blocking wait behavior). | Coroutines multiplex waits inside fewer OS processes (`SWOOLE_HOOK_ALL`). |
| **Worker Sizing** | Size `pm.max_children` dynamically via `(Total RAM - OS/MySQL/Nginx Reserve) / Measured Worker RSS`, verified by load testing for ~30 concurrent requests + overlapping sessions without Nginx queuing. Set `pm.max_requests` to bound drift. | Size `--workers` using the same measured RSS and RAM budget formula. | Fewer workers suffice for high concurrent waits. |
| **Memory Requirement** | Measure actual PHP-FPM worker RSS under OPcache in the target hosting environment before setting `pm.max_children`; do not assume a fixed count without load verification. | Similar RSS when sized for blocking waits; lower per-request CPU boot cost. | Lower total RAM footprint; requires avoiding static/mutable request state leaks. |
| **DB Connections** | At most 1 connection per active worker (`<= pm.max_children` vs. MySQL 8 default `max_connections = 151`); call `DB::disconnect()` during sleep if DB connection limits are tighter. | Persistent connection per worker (`<= worker count`); no transaction held while sleeping. | Requires explicit coroutine-safe connection pooling. |
| **Deployment & 48h Ops** | Standard Nginx + PHP-FPM + MySQL 8 + `systemd`/`supervisord` auto-restart; lowest operational risk. | Single binary + supervisor; minimal extension risk. | Requires `swoole`/`openswoole` PECL extension and coroutine-safety auditing. |

### 2.2 Recovery from Process Restarts During the 48-Hour Window
- **Zero In-Memory Single Source of Truth**: All session state, balances, holds, freezes, rulesets, sequence cursors, and cached responses reside durably in **MySQL 8 InnoDB**.
- **Clean Crash Handling**: Any uncommitted transaction on worker death is rolled back by InnoDB. A short `lease_expires_at_ms` timestamp on `session_events` (`WAITING` rows) allows duplicate retries or subsequent requests to recover a crashed `next_expected_seq` turn cleanly, while `systemd`/`supervisord` restarts crashed PHP workers automatically.

---

## 3. Confirmed Official Requirements (Verified Against Both PDFs)

1. **Duplicate & Stale Sequence Rules (`PS §06, §8.4`, `RL §1.8`)**:
   - Duplicate `(session_id, seq)` with identical payload returns the **exact original response** (`200` or `422`), even if rulesets or balances changed afterwards.
   - Same `(session_id, seq)` with a different payload returns `409 PAYLOAD_MISMATCH`.
   - Valid event arriving after the night moved past its `seq` without it returns `409 STALE_SEQ` (late copies of dropped events arrive `>= 4 s` after slot is given up).
   - Invalid `400` events mutate no state, are not stored, and do not consume their `seq` turn.
2. **Failed `SESSION_START` & `RULES_UPDATE` (`422 COMPILATION_FAILED`) (`PS §5.1, §8.4`, `RL §1.8`)**:
   - Allowed **only** on `SESSION_START` and `RULES_UPDATE` (never the expected answer).
   - **Takes its `seq`'s turn**; duplicates receive `422`.
   - Failed `SESSION_START`: night exists with `config` and `accounts` and **no rules** (every event reaching Step 4 gets the ruleset's `default`).
   - Failed `RULES_UPDATE`: **previous ruleset remains in force**.
3. **Internal Transfers & Analyst Verdicts (`PS §7.4, §10.1, §10.4`)**:
   - `INTERNAL` transfer requires `counterparty.account_id` in `config.accounts` (`400 UNKNOWN_ACCOUNT` otherwise).
   - Approved `INTERNAL` transfer credits receiver immediately; held `INTERNAL` transfer credits receiver **only** when an `ANALYST_VERDICT` with `LEGIT` resolves the open `HOLD`.
   - `ANALYST_VERDICT` with `FRAUD` releases an open `HOLD` back to sender; non-HOLD / resolved / missing / future / non-money `ref_seq` causes no money effect.
   - `ANALYST_VERDICT` (`FRAUD`) on **any** processed `TRANSFER` (regardless of original decision) permanently sets `counterparty.confirmed_fraud = true` for that payee within that session; repeated verdicts change nothing more.
4. **Historical Features (`RL §1.6, §2`)**:
   - History includes all valid, non-duplicate, already-processed events in `seq` order regardless of decision (including resolved `HOLD`s) and regardless of prior rulesets.
   - **Only 6 features include the current event if it qualifies**: `f.agents_90m`, `f.card_max_120m`, `f.cp_senders_30m`, `f.out_sum_30m_inc`, `f.senders_15m`, `f.senders_to_cp_60m`. All other 33 features exclude the current event.
   - Missing grouping key on the current event makes the feature missing (`null`).
   - `facts` on events reaching Step 4 must echo every built-in fact and `f.*` feature referenced by any `enabled: true` rule (even if short-circuited), and **never** `event.*` fields or disabled rules' facts.

---

## 4. Unresolved Specification Ambiguities

1. **Multi-Match Decision Conflict Resolution (`stop: false`)**: Neither PDF explicitly specifies how conflicting decisions from multiple matched rules resolve (severity precedence `DECLINE > HOLD > APPROVE` vs. last-match-wins vs. first-match-wins). Step 6's wording (*"The final decision is DECLINE and any matched DECLINE rule has `freeze`: true"*) aligns with `DECLINE > HOLD > APPROVE`, which we isolate in `OutcomeAggregator` for trivial adjustment if clarified.
2. **`reason_codes` Deduplication & `"NONE"` Stripping**: `PS §8.2` states *"From the matched rules... Order matters. `["NONE"]` when there is nothing to report"*, without specifying whether duplicate reasons across multiple matched rules are deduplicated or whether `"NONE"` is omitted when paired with a fraud family reason.
3. **Consecutive Missing Sequences & `gap_timeout_ms`**: When $k$ consecutive `seq`s are missing before a waiter arrives, the PDFs do not explicitly clarify whether `gap_timeout_ms = 1500 ms` applies sequentially per missing slot (which exceeds the `8 s` HTTP timeout if $k \ge 6$) or once per gap block from the earliest waiter's arrival.
4. **Payload Equality Semantics (`409 PAYLOAD_MISMATCH`)**: Whether key-reordered / whitespace-differing JSON with identical values counts as identical (canonical JSON hash) or mismatched (raw byte hash).
5. **Precedence Between `400` Validation and `409 STALE_SEQ`**: Not stated explicitly, though `PS §8.4` notes *"Each invalid test event has exactly one problem."*

---

## 5. Database & Concurrency Design Decisions

- **8 Tables Confirmed Sufficient**: `night_sessions`, `session_accounts`, `rulesets`, `session_events`, `account_holds`, `hold_hour_usage`, `confirmed_fraud_counterparties`, `ledger_entries`.
- **Exact Idempotent Replay (`MEDIUMBLOB`) vs. Canonical Request Equality**:
  - `session_events.response_json` uses `MEDIUMBLOB` (binary storage with zero charset conversion or MySQL `JSON` normalization) so duplicate deliveries replay the exact original outgoing response **byte-for-byte** (raw byte equality).
  - `session_events.payload_hash` uses SHA-256 over `CanonicalJson` (recursive key-sorted JSON) so incoming requests are compared by **canonical JSON equality** (ignoring client whitespace or object key ordering). Whether `409 PAYLOAD_MISMATCH` treats key-reordered/whitespace-differing JSON as identical or mismatched remains listed in §4 above.
- **Zero Locks During Gap Waits**: Gap polling and duplicate coalescing execute outside `DB::transaction()`.
- **Per-Session Isolation & Lock Order**: `night_sessions` (`WHERE session_id = ? FOR UPDATE`) serializes mutations strictly per session (independent sessions never contend), followed by `session_accounts` in ascending `account_id` order, `hold_hour_usage`, and event/ledger writes, wrapped with bounded transient deadlock retry (`SQLSTATE 40001`).

---

## 6. Risks That Require Testing

1. **Rule Compiler Coverage**: Hidden ruleset rewordings (`Rule Language §1.7`), Bangla/Banglish quoted strings, 5-level nesting, typed mismatch literals (`"the number 1"`), and undefined-metric fallback leaves (must not return `422`).
2. **8-Second Timeout Under Concurrent Bursts + Gap Waits**: Verifying `~30` concurrent requests per account/session plus multi-session overlap and `1500 ms` gap timeouts under real HTTP load on the target PHP-FPM + MySQL 8 configuration.
3. **InnoDB Gap-Lock / Deadlock Behavior**: Verifying concurrent `session_events` inserts + `night_sessions` `FOR UPDATE` turn commits under 30-way concurrency with zero unhandled `500` errors.
4. **Feature Boundary Accuracy**: Verifying `[t - W*60, t]` inclusive endpoints, `floor` minute calculations, Dhaka calendar date diffs, `f.last_memo` null behavior, and the 6 current-event-inclusive features.
5. **Process Crash / Restart Recovery**: Simulating worker termination mid-`WAITING` (`lease_expires_at_ms`) and verifying clean cursor recovery.
