# 02 — System Architecture & Stack Evaluation

---

## 1. Technology Stack & Runtime Evaluation

The selected stack is **PHP 8.2+**, **Laravel 12**, and **MySQL 8**, with **Redis strictly optional**. Below is an objective evaluation against Night Watch's official requirements: bursts of **up to ~30 concurrent requests**, **`1500 ms` gap waits** for out-of-order events, an **8-second per-request HTTP timeout**, **64-bit integer arithmetic**, and **48-hour continuous uptime**.

### 1.1 Stack Suitability Assessment (PHP 8.2+ / Laravel 12 / MySQL 8)

1. **Can Laravel 12 + PHP 8.2+ + MySQL 8 Meet All Official Requirements?**
   - **Yes.** No official requirement makes PHP 8.2+, Laravel 12, or MySQL 8 unsuitable when configured properly:
     - **64-bit Integers**: 64-bit PHP 8.2+ `int` and MySQL 8 `BIGINT` both support signed 64-bit whole numbers (`-2^63` to `2^63 - 1`), covering `Rule Language §1.4` ("may exceed 32 bits").
     - **Deterministic Rule Compilation**: A pure-PHP recursive-descent/phrase parser avoids external LLM API latency, network failures, and non-determinism within the 8-second timeout.
     - **ACID Financial Integrity**: MySQL 8 InnoDB row locks and transactions enforce exact per-session `seq` serialization and ledger consistency.
     - **Readiness**: `GET /health` has a 90-second startup window before the first night, accommodating cold starts cleanly.

2. **PHP-FPM vs. Laravel Octane (FrankenPHP / Swoole) Under ~30 Concurrent Requests & 1500 ms Gap Waits**:

| Dimension | Standard PHP-FPM + MySQL 8 | Laravel Octane (FrankenPHP Worker Mode) + MySQL 8 | Laravel Octane (OpenSwoole / Swoole) + MySQL 8 |
| :--- | :--- | :--- | :--- |
| **Concurrency Model** | 1 OS worker process per open `/decide` request (including `1500 ms` gap waits). | 1 PHP worker thread per open `/decide` request (same blocking model for sleeps unless async). | Coroutine-multiplexed inside worker processes (`SWOOLE_HOOK_ALL` makes `usleep`/PDO non-blocking). |
| **Worker Sizing for ~30 Requests (+ multi-night overlap)** | Size `pm.max_children` dynamically using `(Available RAM - OS/MySQL/Nginx Reserve) / Measured Worker RSS`, targeting enough workers to handle peak concurrent bursts (~30 requests + multi-session overlap) without queuing in Nginx/FPM. Set `pm.max_requests` to bound memory drift and validate via load testing. | Size `--workers` using the same measured worker RSS and RAM budget formula. | Fewer workers needed because coroutines yield during gap waits and DB I/O. |
| **Estimated Memory Footprint** | Measure actual per-worker RSS under OPcache in the target container before finalizing `pm.max_children`; do not assume a fixed count across different RAM tiers. | Comparable per-worker memory to FPM for blocking requests, with lower per-request boot CPU. | Lowest RAM footprint under high concurrent waits; requires careful avoidance of static/request state leaks. |
| **DB Connections** | Must **never** hold an open DB transaction while waiting for a missing `seq`. Calling `DB::disconnect()` (or using short-lived PDO checks) during sleep keeps active MySQL connections low (MySQL 8 default `max_connections = 151`). | Persistent worker DB connections (`<= worker count`); disconnect/release transactions before sleeping. | Connection pool or coroutine-safe PDO; requires explicit pool sizing. |
| **Deployment Complexity** | Standard Nginx + PHP-FPM + MySQL 8 + `systemd`/`supervisord`. Easiest to debug, monitor, and auto-restart over 48 hours. | Single FrankenPHP binary + MySQL 8 + supervisor. | Requires `openswoole`/`swoole` PECL extension + strict coroutine-safety testing. |

3. **Is Redis Genuinely Needed?**
   - **No—Redis is optional, not mandatory.**
   - During a `1500 ms` out-of-order wait under PHP-FPM (without Redis), a waiting request sleeps in short intervals (e.g., `25–50 ms` with slight jitter) and executes a primary-key lookup on `night_sessions(session_id)` to check `next_expected_seq`.
   - At ~30 concurrent requests waiting up to `1.5 s`, `25–50 ms` polling equals `~600–1200` primary-key reads/sec for at most `1.5 s`—easily handled by MySQL 8 InnoDB buffer pool.
   - **When Redis becomes justified**: Only if deploying against an externally managed MySQL instance with very low `max_connections` (e.g., `<= 25`) or tight CPU quotas where replacing PK polling with Redis `BLPOP`/PubSub notifications is beneficial.

4. **Final Runtime Decision**:
   - **Primary Stack**: **PHP 8.2+ + Laravel 12 + MySQL 8** using **PHP-FPM** (OPcache enabled, Query Builder/PDO on the hot path, and `pm.max_children` calculated from measured worker RSS and hosting RAM budget, validated via load testing) **OR Laravel Octane (FrankenPHP/OpenSwoole)** as an optional deployment upgrade if deploying on tighter memory/CPU.
   - **Redis**: Kept **optional** (only enabled if deployment DB connection limits justify PubSub/`BLPOP` wakeups).

---

## 2. High-Level System Architecture

Night Watch is structured as a modular monolith with strict separation between **HTTP transport & validation**, **per-session sequencing & idempotency**, **deterministic rule compilation**, **financial ledger state**, and **stateless rule evaluation**.

```mermaid
flowchart TD
    G["Grader (Concurrent Nights & Rush Bursts)"] -->|GET /health| HC["HealthController"]
    G -->|POST /decide| DC["DecideController"]

    DC --> EV["1. EventValidator (Stateless Schema & Type Checks -> 400)"]
    EV --> SQ["2. SessionSequencer (Idempotency, Stale Check, Gap Wait -> 409)"]
    SQ -->|seq == next_expected_seq| DP["3. EventDispatcher (Route by event.type)"]

    DP -->|SESSION_START / RULES_UPDATE| RC["RuleCompiler (English -> AST JSON, or 422)"]
    DP -->|ANALYST_VERDICT| AV["AnalystVerdictService"]
    DP -->|Non-Money Event| NM["NonMoneyEventHandler"]
    DP -->|Money Event| ME["DecisionPipeline (Steps 1-7)"]

    ME --> LS["LedgerService (Balances, Holds, Freezes)"]
    ME --> HCS["HoldCapacityService (Dhaka Hourly Cap)"]
    ME --> RE["RuleEvaluator (Pure Evaluator)"]

    RE --> FR["FactResolver (Built-in Facts + event.*)"]
    RE --> FC["FeatureCalculator (Windowed Night History)"]

    RC -.->|Stores Compiled AST| DB[("MySQL 8 (InnoDB)")]
    LS <-->|ACID Transaction + Row Lock| DB
    SQ <-->|Inbox, Seq Cursor, Cached Responses| DB
    SQ -.->|Optional Wakeup Signal| RD[("Redis (Optional)")]
```

---

## 3. Components and Responsibilities

| Component | Responsibility | Key Principle |
| :--- | :--- | :--- |
| **`HealthController`** | Responds `200 {"status":"ok"}` after verifying MySQL readiness (`SELECT 1`). | Readiness probe within 90 s. |
| **`DecideController`** | Thin HTTP adapter: decodes/passes raw JSON body, invokes `EventIngestionService`, maps domain result/exceptions to exact HTTP status (`200`, `400`, `409`, `422`). | Zero business logic in controller. |
| **`EventValidator`** | Stateless validation of JSON structure, envelope fields, event-type-specific required fields, enum values, timestamps (`YYYY-MM-DDTHH:MM:SS+06:00`), and `SESSION_START` config shape. | Runs **before** DB sequence registration so `400` errors mutate nothing and never consume `seq`. |
| **`SessionSequencer`** | Manages `(session_id, seq)` registration, canonical payload hash comparison (`409 PAYLOAD_MISMATCH`), cached response replay (idempotency), `STALE_SEQ` detection (`409`), and bounded `gap_timeout_ms` waiting (`1500 ms`). | Strict per-session serialization without cross-session blocking and without holding DB locks while waiting. |
| **`RuleCompiler`** | Tokenizes and parses natural English rule `text` using `KeywordRegistry` and `Rule Language §1.7` conventions into a canonical JSON AST. Completely separate from evaluation. | Pure deterministic compiler; throws `CompilationException` -> `422` only on structural parse failure (unknown domain terms become missing-fact leaves). |
| **`DecisionPipeline`** | Executes the 7-step Bank Mechanics pipeline (`Problem Statement §10.2`) for money events: (1) money-in credit, (2) freeze check, (3) funds check, (4) rule engine, (5) hold capacity check, (6) freeze trigger, (7) apply & store. | Runs inside a single ACID MySQL transaction per event. |
| **`LedgerService`** | Owns account balances, available balance calculation, hold reservations (`HOLD`), hold release/capture (`ANALYST_VERDICT`), `INTERNAL` transfer payee credits, and permanent account freezes. | Prevents negative available balances and double-spending via row-level `FOR UPDATE` locking. |
| **`HoldCapacityService`** | Tracks per-session, per-Dhaka-hour (`YYYY-MM-DDTHH`) final `HOLD` count against `hold_capacity_per_hour`. | Only final `HOLD`s increment count; never decrements on verdict. |
| **`AnalystVerdictService`** | Resolves open `HOLD`s by `ref_seq` (`FRAUD` release / `LEGIT` capture + `INTERNAL` credit) and permanently flags `counterparty.confirmed_fraud` on `FRAUD` verdicts for processed `TRANSFER`s. | Idempotent across repeated verdicts; safe no-op for non-HOLD / missing / future `ref_seq`. |
| **`FactResolver`** | Extracts all `event.<path>` fields and computes the 8 built-in facts (`account.balance`, `txn.hour`, `txn.geo_is_home`, `txn.amount_pct_of_monthly_avg`, `counterparty.*`). | Strictly returns `null` when field/fact is inapplicable or absent. |
| **`FeatureCalculator`** | Computes the 39 `f.*` historical features over prior valid processed events in `seq` order within the same `session_id`. | Computes **only** features referenced by `enabled: true` rules of the live ruleset. |
| **`RuleEvaluator`** | Pure evaluator: sorts compiled enabled rules (`priority ASC, id ASC` code-point), computes all required `facts` for response, evaluates AST condition trees with strict JSON type semantics, aggregates `matched_rules`, `decision`, `reason_codes`, `freeze`, and builds `explanation`. | Side-effect free; depends only on event + resolved facts/features. |

---

## 4. Request Lifecycle (`POST /decide`) & 8-Second Timeout Budget

Every `/decide` request must finish within the official **8-second HTTP timeout** (`Problem Statement §12`):

1. **Parse & Validate (`EventValidator`)**:
   - Validate JSON object (`400 MALFORMED_JSON`), envelope (`400 MISSING_FIELD` / `INVALID_FIELD`), event type (`400 UNKNOWN_TYPE`), session existence (`400 UNKNOWN_SESSION`), schema, and account existence (`400 UNKNOWN_ACCOUNT`).
   - *Any `400` exits immediately with zero DB writes.*
2. **Idempotency & Sequence Gate (`SessionSequencer`)**:
   - Compute canonical SHA-256 hash of normalized event payload.
   - Check `session_events` for `(session_id, seq)`:
     - `COMPLETED` / `FAILED_COMPILATION` -> `409 PAYLOAD_MISMATCH` if hash differs; else exact cached HTTP status (`200` or `422`) and raw `response_json` string.
     - `GIVEN_UP` or `seq < next_expected_seq` -> `409 STALE_SEQ`.
     - `WAITING` (concurrent duplicate) -> `409 PAYLOAD_MISMATCH` if hash differs; else wait until first request completes (or take over if `seq == next_expected_seq` and lease expired after a worker crash).
   - Register `(session_id, seq, payload_hash, status='WAITING')` in `session_events`.
3. **Out-of-Order Wait (`GapWaiter`)**:
   - If `seq > next_expected_seq`, wait without holding any DB transaction or row lock until `next_expected_seq` reaches `seq` or `gap_timeout_ms` (`1500 ms`) expires, leaving `~6500 ms` of the `8000 ms` budget for execution and network overhead.
4. **Atomic Turn Execution (Single MySQL Transaction)**:
   - Acquire `SELECT ... FOR UPDATE` on `night_sessions` row for `session_id` (plus ordered `session_accounts` locks).
   - Re-verify `seq == next_expected_seq`, dispatch (`SESSION_START`, `RULES_UPDATE`, `ANALYST_VERDICT`, non-money, or money `DecisionPipeline`), store exact response in `session_events`, advance `next_expected_seq`, and `COMMIT`.
5. **Reply**: Return the stored HTTP status and JSON response.
