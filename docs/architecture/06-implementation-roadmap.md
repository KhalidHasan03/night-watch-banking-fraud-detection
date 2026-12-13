# 06 — Implementation Roadmap

---

## Phase Overview & Dependencies

```mermaid
flowchart LR
    P1["Phase 1: Scaffold & DB Schema"] --> P2["Phase 2: Validation & Session Lifecycle"]
    P1 --> P3["Phase 3: English Rule Compiler"]
    P3 --> P4["Phase 4: Rule Evaluator, Facts & Features"]
    P2 --> P5["Phase 5: Ledger & Decision Pipeline"]
    P4 --> P5
    P5 --> P6["Phase 6: Sequencer, OOO & Concurrency"]
    P6 --> P7["Phase 7: Night 0, Stress Tests & Deploy"]
```

---

## Phase 1: Project Scaffold, Runtime & Database Schema

**Tasks**:
1. Confirm runtime deployment mode (`PHP 8.2+` + `Laravel 12` + `MySQL 8` on `PHP-FPM`, with Laravel Octane or Redis remaining optional optimizations).
2. Configure `PHP 8.2+` (ensure 64-bit integer support, `mbstring`, `intl` extension for `Normalizer::FORM_C`, `pdo_mysql`).
3. Create MySQL 8 migrations for all 8 tables (`night_sessions`, `session_accounts`, `rulesets`, `session_events`, `account_holds`, `hold_hour_usage`, `confirmed_fraud_counterparties`, `ledger_entries`) with exact composite indexes and `BIGINT` columns.
4. Implement `GET /health` returning `200 {"status":"ok"}` after a DB ping (`SELECT 1`).
5. Implement `CanonicalJson` helper (recursive key sort + SHA-256) and `DhakaClock` helper (`+06:00` hour bucket, calendar date diff, `floor` minutes).

**Testing**: Migration up/down tests; `GET /health` smoke test.
**Completion Criteria**: Clean DB schema migrated on MySQL 8; `/health` responds `200 {"status":"ok"}` well within the 90-second readiness window.

---

## Phase 2: Request Validation (`400`) & Session Lifecycle

**Tasks**:
1. Implement `DecideController` (thin HTTP adapter mapping domain responses and exceptions to `200`/`400`/`409`/`422`).
2. Implement `EventValidator` covering:
   - `MALFORMED_JSON` (invalid JSON or non-object root)
   - `MISSING_FIELD` & `INVALID_FIELD` for common envelope + all 15 event types (including `memo` optionality and `counterparty.first_seen` nullable-but-required key)
   - `UNKNOWN_TYPE`
   - `UNKNOWN_SESSION`
   - `UNKNOWN_ACCOUNT` (sender `account_id` + `INTERNAL` transfer `counterparty.account_id`)
3. Implement `SessionStartHandler` and `SessionEndHandler` (creating `night_sessions` + `session_accounts`).

**Dependencies**: Phase 1.
**Testing**: Unit tests for every `400` error code and every required/optional field across all 15 event types.
**Completion Criteria**: Invalid requests always return exact `400 {"error":"..."}` and leave DB completely untouched.

---

## Phase 3: Deterministic English Rule Compiler

**Tasks**:
1. Build `KeywordRegistry` encoding all:
   - 12 event types (plain names)
   - 36 `event.<path>` fields
   - 8 built-in facts
   - 39 historical `f.*` features (including exact `{N}` window allowlists and entity keys)
   - Outcome & reason keywords
   - Enum plain-word mappings (`rail`, `segment`, `age_band`, `entry_mode`, `verdict`)
2. Build `OutcomeSplitter` (handling condition-first and outcome-first rule phrasings, optional `"freeze the account"`, mandatory stop/continue phrases).
3. Build `RuleTokenizer` (quote-preserving Bangla/Banglish/English string handling, 64-bit integer parsing).
4. Build `ConditionParser` (recursive descent for `all`, `any`, `not`, empty lists, typed literals `"the number 1"`, `"the string \"7000\""`, all 10 operators, and unsupported-fact fallback leaves).
5. Build `RuleCompiler` orchestrator: sort enabled rules (`priority ASC, id ASC` code-point), generate `required_facts` manifest, throw `CompilationException` (`422`) on unparseable rules, and handle `SESSION_START` / `RULES_UPDATE` fallback state.

**Dependencies**: Phase 1.
**Testing**: Unit tests against Night 0 `R-1` and `R-2` rules, all §1.7 wording variations, 5-level nested conditions, Bangla quoted strings, undefined metric leaves, and malformed rule `422` tests.
**Completion Criteria**: Compiles Night 0 `R-1` and `R-2` to exact ASTs deterministically in-process with zero external calls.

---

## Phase 4: Rule Evaluator, FactResolver & FeatureCalculator

**Tasks**:
1. Implement `FactResolver` (`event.*` dotted lookup + all 8 built-in facts including `counterparty.first_seen_days` Dhaka calendar diff and `counterparty.mins_since_beneficiary_add`).
2. Implement `FeatureCalculator` grouping requested `f.*` features by entity key, executing indexed queries against `session_events (status = 'COMPLETED' AND seq < current.seq)`, enforcing missing-key -> `null`, inclusive `[t - W*60, t]` windows, current-event inclusivity on the 6 `_inc` / distinct features, and latest-event null semantics.
3. Implement `OperatorEvaluator` (strict JSON types, missing/type-mismatch -> `false` except `is_missing`, 64-bit int comparisons, Unicode NFC + lowercase `contains_any`).
4. Implement `RuleEvaluator` (computing full `required_facts` map, ordered rule execution, `stop` short-circuiting, outcome aggregation, `explanation` formatting).

**Dependencies**: Phase 3.
**Testing**: Comprehensive unit + DB integration tests for all 8 built-in facts, all 39 `f.*` features, boundary timestamps (`t - W` exact match), type mismatch edge cases, and Night 0 `seq = 6`.
**Completion Criteria**: Evaluator reproduces exact `facts`, `matched_rules`, `decision`, and `reason_codes` on Night 0 `seq = 6` and synthetic edge-case matrices.

---

## Phase 5: Bank Mechanics, Ledger & Decision Pipeline

**Tasks**:
1. Implement `LedgerService`:
   - Money-in credits (`SALARY_CREDIT`, `REMITTANCE_IN`, even into frozen accounts)
   - Freeze checks & permanent freezing (`is_frozen = 1`)
   - Available balance checks, `APPROVE` debit, `INTERNAL` payee credit, `HOLD` reservation
   - Append-only `ledger_entries` writes
2. Implement `HoldCapacityService` (per-session Dhaka hour bucket `used_count` check & increment).
3. Implement `AnalystVerdictService`:
   - Open `HOLD` resolution (`FRAUD` release vs `LEGIT` capture + `INTERNAL` receiver credit)
   - No-op safety for non-HOLD / resolved / given-up / future / missing `ref_seq`
   - Permanent `confirmed_fraud_counterparties` insertion on `FRAUD` verdict for any processed `TRANSFER`
4. Implement `DecisionPipeline` executing Steps 1–7 atomically inside a DB transaction.

**Dependencies**: Phases 2, 4.
**Testing**: Financial invariant tests (`opening + credits - debits - open_holds == available_balance`), `INTERNAL` transfer hold+LEGIT tests, capacity exhaustion tests, freeze-after-decline tests.
**Completion Criteria**: All financial mechanics pass end-to-end sequentially on synthetic nights.

---

## Phase 6: Sequencer, Idempotency, Out-of-Order & Concurrency

**Tasks**:
1. Implement `SessionSequencer` (`session_events` lookup/insert, `409 PAYLOAD_MISMATCH`, `409 STALE_SEQ`, exact cached replay, concurrent duplicate coalescing, `lease_expires_at_ms` crash recovery).
2. Implement `GapWaiter` (bounded `gap_timeout_ms = 1500 ms` waiting via jittered PK polling or optional Redis/Octane wakeup without holding DB locks, `GIVEN_UP` slot insertion upon timeout).
3. Wire per-session `night_sessions` `FOR UPDATE` transaction + bounded transient deadlock retry wrapping turn execution.

**Dependencies**: Phase 5.
**Testing**: Multi-process / concurrent HTTP tests for rush bursts (30 concurrent requests), OOO waves (`[4, 3]`, `[5, 3, 4]`), dropped events + late copy (`>= 4 s` -> `409 STALE_SEQ`), duplicate deliveries before/after `RULES_UPDATE`, and cross-session isolation.
**Completion Criteria**: Zero race conditions, zero double-spends, and all concurrent burst/OOO requests complete within the 8-second HTTP timeout.

---

## Phase 7: Night 0 Validation, Stress Testing & Deployment

**Tasks**:
1. Build Night 0 replay runner loading `docs/Night_Watch_Night_0.json`, preserving wave timing/OOO order, and asserting HTTP status + every graded field.
2. Run load/soak tests simulating multiple concurrent nights with ~30-request rush bursts and dropped events on the target production container specs.
3. Deploy behind HTTPS (Nginx + PHP-FPM or Octane + MySQL 8), verify `GET /health` readiness `< 90 s`, configure `systemd`/`supervisord` auto-restart and `pm.max_children` / MySQL `max_connections` for 48-hour stability.

**Dependencies**: Phase 6.
**Testing**: Full Night 0 pass (100% exact match) + concurrency soak suite + worker restart recovery test.
**Completion Criteria**: Deployed HTTPS service passing Night 0 and concurrency stress suite with every `/decide` request completing within the official 8-second timeout.
