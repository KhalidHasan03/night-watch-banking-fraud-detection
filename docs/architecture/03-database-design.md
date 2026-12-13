# 03 — Database Design (MySQL 8 InnoDB)

---

## 1. Design Principles & Session Isolation Strategy

1. **Strict Logical Session Isolation**: Every table storing runtime, ledger, ruleset, hold, or event state includes `session_id VARCHAR(64) NOT NULL` as the leading column of its Primary Key or Composite Unique Index. Every query and mutation scopes strictly by `WHERE session_id = ?`. Zero global mutable state exists across nights.
2. **64-Bit Integer Precision**: All monetary amounts, balances, sequence numbers, and timestamps use signed `BIGINT` (`64-bit`), safely handling values exceeding 32-bit integers (`Rule Language §1.4`).
3. **Indexed Event History for Feature Queries**: Rather than parsing JSON payloads repeatedly during feature computation, `session_events` extracts the fixed set of feature-relevant attributes into nullable indexed columns alongside the raw JSON payload. Composite indexes on `(session_id, <entity_key>, event_type, ts_epoch, seq)` allow InnoDB to satisfy historical feature lookups directly via index range scans.
4. **Byte-for-Byte Response Preservation (`MEDIUMBLOB`) vs. Canonical Request Equality**:
   - **Outgoing Response Preservation (Raw Byte Equality)**: Once an event reaches `COMPLETED` or `FAILED_COMPILATION`, its exact HTTP status and raw serialized JSON response bytes are stored in `response_json` (`MEDIUMBLOB`, binary storage with zero character-set conversion or MySQL `JSON` normalization) so duplicate deliveries replay the exact original bytes verbatim.
   - **Incoming Request Comparison (Canonical JSON Equality)**: Incoming `POST /decide` payloads are normalized via recursive key sorting (`CanonicalJson`) and hashed with SHA-256 (`payload_hash`) to detect `409 PAYLOAD_MISMATCH` without false positives from whitespace or JSON object key reordering (as distinct from raw byte equality of the request body).
5. **Single-Transaction Financial Integrity**: Balance updates, hold reservations/resolutions, freezes, hourly hold capacity increments, and event completion happen inside one ACID InnoDB transaction under a per-session row lock on `night_sessions`.

---

## 2. Entity-Relationship Overview

```mermaid
erDiagram
    night_sessions ||--o{ session_accounts : owns
    night_sessions ||--o{ rulesets : stores
    night_sessions ||--o{ session_events : sequences
    night_sessions ||--o{ account_holds : tracks
    night_sessions ||--o{ hold_hour_usage : caps
    night_sessions ||--o{ confirmed_fraud_counterparties : flags
    night_sessions ||--o{ ledger_entries : audits

    night_sessions {
        varchar session_id PK
        bigint next_expected_seq
        bigint active_ruleset_id FK
        int hold_capacity_per_hour
        int gap_timeout_ms
    }
    session_accounts {
        varchar session_id PK
        varchar account_id PK
        varchar customer_id
        bigint available_balance
        bigint reserved_balance
        tinyint is_frozen
    }
    session_events {
        bigint id PK
        varchar session_id UK
        bigint seq UK
        varchar event_type
        bigint ts_epoch
        varchar status
        char payload_hash
        mediumblob response_json
    }
    account_holds {
        varchar session_id PK
        bigint seq PK
        varchar account_id
        bigint amount
        varchar status
    }
```

---

## 3. Table Specifications

### 3.1 `night_sessions`
Stores session configuration, sequence cursor, active ruleset pointer, and acts as the **per-session mutex row** (`SELECT ... FOR UPDATE`).

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `session_id` | `VARCHAR(64)` | `PRIMARY KEY` | Unique identifier of the night. |
| `night_start_epoch` | `BIGINT` | `NOT NULL` | `config.night_start` Unix seconds. |
| `night_end_epoch` | `BIGINT` | `NOT NULL` | `config.night_end` Unix seconds. |
| `hold_capacity_per_hour` | `INT` | `NOT NULL` | Max analyst holds per Dhaka hour. |
| `gap_timeout_ms` | `INT` | `NOT NULL` | Out-of-order missing-slot timeout (`1500`). |
| `next_expected_seq` | `BIGINT` | `NOT NULL DEFAULT 1` | Next `seq` eligible to execute in order. |
| `active_ruleset_id` | `BIGINT UNSIGNED` | `NULL` | FK to `rulesets.id` currently in force (`NULL` if `SESSION_START` compiled `422`). |
| `default_decision` | `ENUM('APPROVE','HOLD','DECLINE')` | `NOT NULL DEFAULT 'APPROVE'` | Fallback decision from `SESSION_START` or latest valid `RULES_UPDATE`. |
| `default_reason` | `VARCHAR(64)` | `NOT NULL DEFAULT 'NONE'` | Fallback reason code. |
| `status` | `ENUM('ACTIVE','ENDED')` | `NOT NULL DEFAULT 'ACTIVE'` | Set to `ENDED` upon `SESSION_END`. |
| `created_at` | `TIMESTAMP(3)` | `NOT NULL DEFAULT CURRENT_TIMESTAMP(3)` | Audit timestamp. |
| `updated_at` | `TIMESTAMP(3)` | `NOT NULL DEFAULT CURRENT_TIMESTAMP(3)` | Updated on cursor/ruleset change. |

*Design rationale*: Locking the single `night_sessions` row via `FOR UPDATE` guarantees strict `seq` execution and eliminates multi-table deadlocks across accounts (including `INTERNAL` transfers touching two accounts).

---

### 3.2 `session_accounts`
Tracks each Byte City Bank `A-...` account initialized in `SESSION_START.config.accounts`.

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `session_id` | `VARCHAR(64)` | `NOT NULL`, FK -> `night_sessions` | Session isolation key. |
| `account_id` | `VARCHAR(64)` | `NOT NULL` | Account ID (`A-...`). |
| `customer_id` | `VARCHAR(64)` | `NOT NULL` | Owning customer ID (`C-...`, 1:1 per spec). |
| `opening_balance` | `BIGINT` | `NOT NULL` | Initial balance from `config.accounts`. |
| `available_balance` | `BIGINT` | `NOT NULL` | Spendable balance (`opening + credits - approved_debits - open_holds`). |
| `reserved_balance` | `BIGINT` | `NOT NULL DEFAULT 0` | Sum of currently `OPEN` `HOLD` amounts. |
| `is_frozen` | `TINYINT(1)` | `NOT NULL DEFAULT 0` | Permanent freeze flag (`1` = frozen for rest of night). |
| `frozen_at_seq` | `BIGINT` | `NULL` | `seq` that triggered the freeze. |

- **Primary Key**: `(session_id, account_id)`
- **Index**: `(session_id, customer_id)`

---

### 3.3 `rulesets`
Stores compiled ruleset snapshots from `SESSION_START` and `RULES_UPDATE`.

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` | `PRIMARY KEY AUTO_INCREMENT` | Surrogate ID. |
| `session_id` | `VARCHAR(64)` | `NOT NULL`, FK -> `night_sessions` | Session scope. |
| `seq` | `BIGINT` | `NOT NULL` | `seq` of `SESSION_START` or `RULES_UPDATE`. |
| `version` | `VARCHAR(128)` | `NOT NULL` | Ruleset `version` string. |
| `default_decision` | `ENUM('APPROVE','HOLD','DECLINE')` | `NOT NULL` | Ruleset default decision. |
| `default_reason` | `VARCHAR(64)` | `NOT NULL` | Ruleset default reason. |
| `compiled_rules_json` | `JSON` | `NOT NULL` | Pre-sorted array of compiled AST rules (`enabled == true` only). |
| `required_facts_json` | `JSON` | `NOT NULL` | Precomputed list of built-in facts and `f.*` features referenced by enabled rules. |
| `compilation_status` | `ENUM('COMPILED','FAILED')` | `NOT NULL` | `COMPILED` or `FAILED` (`422`). |
| `error_detail` | `TEXT` | `NULL` | Diagnostic message if compilation failed. |

- **Unique Index**: `(session_id, seq)`

*Design rationale*: Precomputing `required_facts_json` at compile time avoids AST traversal on every money-out event and guarantees `facts` in `/decide` responses matches §8.2 identically.

---

### 3.4 `session_events`
Unified **sequencer inbox**, **idempotency cache**, and **indexed historical event log** for feature calculation.

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` | `PRIMARY KEY AUTO_INCREMENT` | Surrogate PK. |
| `session_id` | `VARCHAR(64)` | `NOT NULL`, FK -> `night_sessions` | Session isolation key. |
| `seq` | `BIGINT` | `NOT NULL` | Event sequence number `1..N`. |
| `event_type` | `VARCHAR(32)` | `NOT NULL` | Event type or `'MISSING'` when `GIVEN_UP`. |
| `ts_epoch` | `BIGINT` | `NULL` | `event.ts` in Unix seconds. |
| `ts_iso` | `VARCHAR(32)` | `NULL` | Original `event.ts` string. |
| `dhaka_date` | `DATE` | `NULL` | Dhaka calendar date (`YYYY-MM-DD`) of `ts`. |
| `dhaka_hour_bucket` | `CHAR(13)` | `NULL` | Dhaka hour (`YYYY-MM-DDTHH`) for hold capacity. |
| `payload_hash` | `CHAR(64)` | `NOT NULL` | SHA-256 of canonicalized request JSON (`''` if `GIVEN_UP`). |
| `status` | `ENUM('WAITING','COMPLETED','FAILED_COMPILATION','GIVEN_UP')` | `NOT NULL` | Lifecycle state of `seq`. |
| `first_seen_at_ms` | `BIGINT` | `NOT NULL` | Arrival timestamp in epoch ms (gap timeout tracking). |
| `lease_expires_at_ms` | `BIGINT` | `NULL` | Short execution lease timestamp in epoch ms (crash recovery for in-flight `WAITING` rows). |
| `http_status` | `SMALLINT` | `NULL` | Cached HTTP status (`200` or `422`). |
| `response_json` | `MEDIUMBLOB` | `NULL` | Exact byte-for-byte cached JSON response payload for idempotent replay. |
| `decision` | `VARCHAR(16)` | `NULL` | Stored decision (`APPROVE`/`HOLD`/`DECLINE`/`ACK`). |
| `customer_id` | `VARCHAR(64)` | `NULL` | Extracted `customer.id`. |
| `account_id` | `VARCHAR(64)` | `NULL` | Extracted `account_id`. |
| `amount` | `BIGINT` | `NULL` | Extracted `amount` (money events). |
| `rail` | `VARCHAR(16)` | `NULL` | Extracted `rail` (`TRANSFER`). |
| `device_id` | `VARCHAR(64)` | `NULL` | Extracted `device_id`. |
| `card_id` | `VARCHAR(64)` | `NULL` | Extracted `card_id`. |
| `agent_id` | `VARCHAR(64)` | `NULL` | Extracted `agent_id`. |
| `counterparty_account_id` | `VARCHAR(64)` | `NULL` | Extracted `counterparty.account_id`. |
| `counterparty_first_seen_null` | `TINYINT(1)` | `NULL` | `1` if `counterparty.first_seen` is `null`/missing (`TRANSFER`). |
| `login_success` | `TINYINT(1)` | `NULL` | Extracted `success` (`LOGIN`). |
| `memo` | `TEXT` | `NULL` | Extracted `memo` (`TRANSFER`, `MFS_CASHOUT`). |
| `reset_method` | `VARCHAR(128)` | `NULL` | Extracted `method` (`PASSWORD_RESET`). |
| `new_device_id` | `VARCHAR(64)` | `NULL` | Extracted `new_device_id` (`DEVICE_CHANGE`). |
| `beneficiary_account_id` | `VARCHAR(64)` | `NULL` | Extracted `beneficiary.account_id` (`BENEFICIARY_ADD`). |
| `raw_payload_json` | `JSON` | `NULL` | Full incoming JSON payload. |

#### Indexes on `session_events`
- **Unique Key**: `uk_session_seq (session_id, seq)` — enforces one canonical record per `(session_id, seq)` and prevents duplicate execution under concurrent identical deliveries.
- **Sequencer Lookup**: `idx_seq_status (session_id, status, seq)`
- **Account Features** (`f.out_count_*`, `f.out_sum_*`, `f.mins_since_out`, `f.last_memo`, `f.last_out_memo`, `f.agents_90m`, `f.bills_20m`, `f.cashouts_10m`, `f.cash_max_45m`, `f.tr_max_60m`, `f.out_new_sum_90m`):
  `idx_feat_account (session_id, status, account_id, event_type, ts_epoch, seq)`
- **Customer Features** (`f.failed_logins_*`, `f.failed_25m`, `f.mins_since_*`, `f.devices_60m`, `f.cust_amt_60m`, `f.cash_count_60m`, `f.last_reset_method`, `f.new_device`, `counterparty.mins_since_beneficiary_add`):
  `idx_feat_customer (session_id, status, customer_id, event_type, ts_epoch, seq)`
- **Card Features** (`f.card_*`, `f.small_card_10m`):
  `idx_feat_card (session_id, status, card_id, event_type, ts_epoch, seq)`
- **Device Features** (`f.dev_big_60m`, `f.dev_fail_30m`, `f.dev_people_60m`):
  `idx_feat_device (session_id, status, device_id, event_type, ts_epoch, seq)`
- **Counterparty Features** (`f.cp_senders_30m`, `f.payers_60m`, `f.senders_15m`, `f.senders_to_cp_60m`):
  `idx_feat_cp (session_id, status, counterparty_account_id, event_type, ts_epoch, seq)`

---

### 3.5 `account_holds`
Tracks open and resolved `HOLD` reservations for `ANALYST_VERDICT`.

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `session_id` | `VARCHAR(64)` | `NOT NULL`, FK -> `night_sessions` | Session scope. |
| `seq` | `BIGINT` | `NOT NULL` | `seq` of the held money-out event. |
| `account_id` | `VARCHAR(64)` | `NOT NULL` | Sender account ID. |
| `event_type` | `VARCHAR(32)` | `NOT NULL` | Money-out event type (`TRANSFER`, etc.). |
| `rail` | `VARCHAR(16)` | `NULL` | `INTERNAL` vs external (determines receiver credit on `LEGIT`). |
| `counterparty_account_id` | `VARCHAR(64)` | `NULL` | Receiver account if `TRANSFER`. |
| `amount` | `BIGINT` | `NOT NULL` | Reserved Taka amount. |
| `dhaka_hour_bucket` | `CHAR(13)` | `NOT NULL` | Hour bucket in which the hold occurred. |
| `status` | `ENUM('OPEN','RELEASED_FRAUD','CAPTURED_LEGIT')` | `NOT NULL DEFAULT 'OPEN'` | Resolution state. |
| `resolved_by_seq` | `BIGINT` | `NULL` | `seq` of the resolving `ANALYST_VERDICT`. |

- **Primary Key**: `(session_id, seq)`

---

### 3.6 `hold_hour_usage`
Enforces `hold_capacity_per_hour` per Dhaka calendar hour.

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `session_id` | `VARCHAR(64)` | `NOT NULL`, FK -> `night_sessions` | Session scope. |
| `dhaka_hour_bucket` | `CHAR(13)` | `NOT NULL` | `YYYY-MM-DDTHH` in `+06:00`. |
| `used_count` | `INT` | `NOT NULL DEFAULT 0` | Count of final `HOLD`s in this hour (never decremented). |

- **Primary Key**: `(session_id, dhaka_hour_bucket)`

---

### 3.7 `confirmed_fraud_counterparties`
Tracks payees confirmed as fraudsters by `ANALYST_VERDICT` (`verdict = FRAUD`) on a `TRANSFER`.

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `session_id` | `VARCHAR(64)` | `NOT NULL`, FK -> `night_sessions` | Session scope. |
| `counterparty_account_id` | `VARCHAR(64)` | `NOT NULL` | Payee account ID (`A-...` or `X-...`). |
| `confirmed_by_seq` | `BIGINT` | `NOT NULL` | `ANALYST_VERDICT` `seq` that confirmed fraud. |

- **Primary Key**: `(session_id, counterparty_account_id)`

---

### 3.8 `ledger_entries`
Append-only financial audit log for every balance mutation (`CREDIT`, `DEBIT`, `HOLD_RESERVE`, `HOLD_RELEASE`, `HOLD_CAPTURE`).

| Column | Type | Constraints | Purpose |
| :--- | :--- | :--- | :--- |
| `id` | `BIGINT UNSIGNED` | `PRIMARY KEY AUTO_INCREMENT` | Surrogate PK. |
| `session_id` | `VARCHAR(64)` | `NOT NULL` | Session scope. |
| `seq` | `BIGINT` | `NOT NULL` | Event `seq` causing the entry. |
| `account_id` | `VARCHAR(64)` | `NOT NULL` | Affected account. |
| `entry_type` | `ENUM('CREDIT','DEBIT','HOLD_RESERVE','HOLD_RELEASE','HOLD_CAPTURE')` | `NOT NULL` | Ledger movement kind. |
| `amount` | `BIGINT` | `NOT NULL` | Positive Taka amount. |
| `available_balance_after` | `BIGINT` | `NOT NULL` | Account available balance after this entry. |
| `created_at` | `TIMESTAMP(3)` | `NOT NULL DEFAULT CURRENT_TIMESTAMP(3)` | Audit timestamp. |

- **Index**: `idx_ledger_session_acc (session_id, account_id, id)`
- **Index**: `idx_ledger_session_seq (session_id, seq)`

---

## 4. Schema Sufficiency, Foreign Keys & Transaction Boundaries

### 4.1 Schema Sufficiency Review (8-Table Verification)
The 8 tables above satisfy every official state requirement with zero missing entities:

| Requirement | Backing Table(s) & Columns |
| :--- | :--- |
| Exact original response storage (idempotency) | `session_events` (`uk_session_seq`, `payload_hash`, `http_status`, `response_json` `MEDIUMBLOB`, `status`) |
| Session-specific event history | `session_events` (all feature indexes lead with `session_id, status`) |
| Available balance & reserved holds | `session_accounts` (`opening_balance`, `available_balance`, `reserved_balance`), `account_holds`, `ledger_entries` |
| `INTERNAL` transfer sender & receiver effects | `session_accounts` (sender debit/reserve + receiver credit when `APPROVE`), `account_holds` (`rail`, `counterparty_account_id`) |
| `ANALYST_VERDICT` resolution | `account_holds` (`status`, `resolved_by_seq`) + `session_events` lookup for `TRANSFER` payees |
| Hourly hold capacity | `hold_hour_usage` (`(session_id, dhaka_hour_bucket)` -> `used_count`) |
| Confirmed fraudulent counterparties | `confirmed_fraud_counterparties` (`(session_id, counterparty_account_id)`) |
| Rule versions & failed compilation (`422`) | `rulesets` (`compilation_status`, `compiled_rules_json`, `required_facts_json`), `night_sessions` (`active_ruleset_id`, `default_decision`, `default_reason`) |

### 4.2 Foreign Key Policies
- `session_accounts.session_id`, `rulesets.session_id`, `session_events.session_id`, `account_holds.session_id`, `hold_hour_usage.session_id`, `confirmed_fraud_counterparties.session_id`, and `ledger_entries.session_id` all reference `night_sessions(session_id) ON DELETE CASCADE` (allowing clean test teardown without cross-session interference).
- `night_sessions.active_ruleset_id` references `rulesets(id) ON DELETE SET NULL` (inserted after `night_sessions` inside the `SESSION_START` transaction).
- `account_holds(session_id, seq)` logically corresponds to `session_events(session_id, seq)` (`ON DELETE CASCADE` via `night_sessions`).

### 4.3 ACID Transaction Boundaries & Lock Acquisition Order
1. **Stateless Validation (`400`) & Gap Waiting**: Execute **outside** any `DB::transaction()`. Never hold row locks while sleeping on `gap_timeout_ms`.
2. **Turn Execution (`DB::transaction()`)**: Wraps exactly one `seq` turn per commit in this fixed lock order:
   1. `night_sessions` row `WHERE session_id = ? FOR UPDATE` (per-session root mutex; different sessions never contend).
   2. `session_accounts` rows (for `INTERNAL` transfers touching two accounts, lock both in ascending `account_id` order via `ORDER BY account_id ASC FOR UPDATE`).
   3. `hold_hour_usage` row (for `HOLD` capacity check/increment).
   4. `account_holds` / `confirmed_fraud_counterparties` / `rulesets` / `ledger_entries` / `session_events` updates and `night_sessions.next_expected_seq` increment.
   5. `COMMIT` (or `ROLLBACK` on unexpected failure, leaving `session_events` cleanly at `WAITING`).
