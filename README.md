
# Night Watch

### Deterministic Banking Fraud Decision Engine

**Detect Risks. Prevent Fraud. Protect Financial Operations.**

Night Watch is a deterministic banking fraud decision engine built with Laravel 12, PHP 8.2, and MySQL 8. It simulates an overnight banking event stream and evaluates financial activities in real time, returning `APPROVE`, `HOLD`, or `DECLINE` decisions based on configurable, human-readable fraud detection rules.

The system focuses on reliable event processing, transaction risk evaluation, session-level state management, financial ledger integrity, and concurrency-safe decision execution.

It also includes an operational dashboard and event simulator with a custom cosmic galaxy-inspired glassmorphism interface.

> **Core Principle:** Financial decisions must be deterministic, explainable, auditable, and reproducible. No LLM is used in the transaction decision path.

---

## Table of Contents

- [Problem Statement](#problem-statement)
- [Solution Overview](#solution-overview)
- [Key Features](#key-features)
- [System Architecture](#system-architecture)
- [Technology Stack](#technology-stack)
- [How It Works](#how-it-works)
- [Fraud Rule Engine](#fraud-rule-engine)
- [Event Processing & Reliability](#event-processing--reliability)
- [Financial Ledger & Hold Management](#financial-ledger--hold-management)
- [Database Design](#database-design)
- [API Documentation](#api-documentation)
- [Installation & Setup](#installation--setup)
- [Environment Configuration](#environment-configuration)
- [Testing & Validation](#testing--validation)
- [Night 0 Replay & Stress Testing](#night-0-replay--stress-testing)
- [Deployment](#deployment)
- [User Interface](#user-interface)
- [Project Structure](#project-structure)
- [Known Limitations](#known-limitations)
- [Documentation](#documentation)
- [License](#license)

---

## Problem Statement

Digital banking systems process a continuous stream of financial activities, including transfers, card payments, mobile financial service withdrawals, beneficiary additions, and account access events.

Detecting suspicious activity is challenging when multiple events occur within a short period, arrive out of order, or are delivered more than once.

A reliable fraud prevention system must be able to:

- Identify suspicious transaction patterns.
- Evaluate customer and account activity using contextual information.
- Prevent duplicate transaction processing.
- Handle concurrent and out-of-order events safely.
- Protect account balances during transaction reviews.
- Maintain a complete and auditable record of financial decisions.
- Explain why a particular transaction was approved, held, or declined.

## Solution Overview

Night Watch addresses these challenges through a deterministic, rule-based banking decision engine.

It processes simulated banking events sequentially within each session, calculates relevant risk facts, evaluates configurable fraud rules, and executes the appropriate financial action.

The system provides:

- Rule-based fraud detection with human-readable rule definitions.
- Stateful transaction and account management.
- Explainable decision responses.
- Idempotent event processing.
- Concurrency-safe session execution.
- Financial hold and ledger management.
- Analyst verdict workflows.
- Event replay and multi-worker stress testing.
- An operational dashboard for monitoring system activity.

---

## Key Features

### 1. Deterministic Fraud Decision Engine

- Evaluates financial events against prioritized rules.
- Supports `APPROVE`, `HOLD`, and `DECLINE` decisions.
- Returns matched rules, reason codes, facts, and explanations.
- Supports account freezing through applicable decline rules.
- Produces reproducible decisions without an LLM in the decision path.

### 2. Natural-Language Rule Compiler

- Converts human-readable fraud rules into a normalized Abstract Syntax Tree (AST).
- Supports logical conditions such as AND, OR, and NOT.
- Supports comparison operators and threshold-based conditions.
- Validates rule structure before execution.
- Supports runtime ruleset updates.

### 3. Stateful Banking Ledger

- Maintains session-specific account balances.
- Tracks available and reserved balances.
- Records financial credits and debits.
- Supports account freezing.
- Maintains auditable ledger entries.

### 4. Transaction Hold Management

- Reserves funds when a transaction receives a `HOLD` decision.
- Enforces configurable hourly hold capacity.
- Releases held funds when an analyst confirms fraud.
- Captures held funds when an analyst confirms a transaction is legitimate.

### 5. Analyst Verdict Workflow

Supports two analyst outcomes:

| Verdict | Action |
|---|---|
| `FRAUD` | Releases the transaction hold |
| `LEGIT` | Captures the reserved funds |

Confirmed fraudulent counterparties are also tracked for future evaluation.

### 6. Reliable Event Processing

- Strict per-session event sequencing.
- Canonical JSON hashing for idempotency.
- Duplicate request coalescing.
- Out-of-order event handling.
- Missing event gap detection.
- Lease-based recovery.
- Byte-exact response replay.
- MySQL deadlock retry mechanisms.

### 7. Simulation & Observability

- Interactive Night 0 simulator.
- Session and event monitoring.
- Transaction decision history.
- Fraud and hold monitoring.
- Ledger inspection.
- Multi-worker stress testing.

---

## System Architecture

Night Watch follows a modular, domain-oriented architecture that separates event processing, rule evaluation, financial operations, and session lifecycle management.

```text
Client / Simulator / Grader
          |
          v
      POST /decide
          |
          v
    DecideController
          |
          v
      DecideService
          |
          +-----------------------------+
          |                             |
          v                             v
   EventValidator             SessionLifecycleService
          |                    (Cursor, Leases, Replay)
          |                             |
          +--------------+--------------+
                         |
                         v
                 DecisionPipeline
                         |
             +-----------+-----------+
             |           |           |
             v           v           v
        RuleEngine     Ledger    HoldCapacity
             |         Service      Service
             |
       +-----+------+
       |            |
       v            v
  FactResolver  FeatureCalculator
       |
       v
  OperatorEvaluator
             |
             v
    AnalystVerdictService
             |
             v
           MySQL 8
```

### Core Architectural Modules

| Module | Responsibility |
|---|---|
| Banking | Decision pipeline, ledger, hold capacity, analyst verdicts |
| Evaluation | Rule evaluation, facts, features, operators |
| Rules | Natural-language rule compilation and ruleset storage |
| Sessions | Event sequencing, lifecycle, replay, and idempotency |
| Validation | Event envelope and type-specific validation |
| Support | Canonical JSON, time handling, deadlock retries, replay utilities |

---

## Technology Stack

| Technology | Version / Usage |
|---|---|
| PHP | 8.2+ |
| Laravel | 12.x |
| MySQL | 8.0 |
| PHPUnit | 11.5 |
| Frontend | Laravel Blade |
| Styling | Custom CSS / Glassmorphism |
| Web Server | Nginx |
| PHP Runtime | PHP-FPM 8.2 |
| Containerization | Docker Compose |

**Frontend architecture:** The operational console is server-rendered using Blade with a self-contained static stylesheet. Node.js is not required to run the Night Watch UI.

---

## How It Works

The primary decision endpoint receives banking events through a structured JSON request.

Each event contains:

- A unique session identifier.
- A sequence number.
- An event type.
- Event and receiving timestamps.
- Event-specific customer, account, device, or transaction information.

### Decision Lifecycle

1. **Event Validation** — Validates the event structure, required fields, data types, and supported event types.
2. **Session Management** — Identifies the session and checks its expected event sequence.
3. **Idempotency Check** — Uses canonical JSON hashing to identify duplicate or mismatched requests.
4. **Feature Calculation** — Resolves relevant historical facts and activity windows.
5. **Rule Evaluation** — Evaluates applicable fraud rules according to their priority.
6. **Decision Execution** — Determines whether the transaction should be approved, held, or declined.
7. **Ledger Update** — Updates account balances and reservations when applicable.
8. **Response Persistence** — Stores the completed response for deterministic replay.

### Supported Decisions

| Decision | Description |
|---|---|
| `APPROVE` | Allows the transaction to proceed. |
| `HOLD` | Reserves funds for further review. |
| `DECLINE` | Rejects the transaction. |

---

## Fraud Rule Engine

One of Night Watch's core components is its human-readable fraud rule compiler.

Instead of requiring developers to write complex conditions directly in code, rules can be defined using structured natural-language phrases.

### Example Rule

```text
If the customer's SIM was swapped 60 minutes ago or less,
and it's a transfer to a payee they have never paid before,
and the amount is 50000 Taka or more,
then decline it as an account takeover,
freeze the account, and don't check any further rules.
```

### Compiled Rule Representation

The compiler converts the rule into a normalized AST:

```json
{
  "id": "R-ATO-02",
  "priority": 10,
  "when": {
    "all": [
      {
        "fact": "f.mins_since_sim_swap",
        "op": "lte",
        "value": 60
      }
    ]
  },
  "then": {
    "decision": "DECLINE",
    "reason": "ACCOUNT_TAKEOVER",
    "freeze": true
  },
  "stop": true
}
```

*The example above illustrates the compiled rule structure.*

### Supported Logical Operations

- `all` — All conditions must match.
- `any` — At least one condition must match.
- `not` — Negates a condition.

### Supported Comparison Operators

- `is_missing`
- `eq`
- `neq`
- `gt`
- `gte`
- `lt`
- `lte`

The evaluator also supports `in`, `not_in`, and `contains_any`, although the current natural-language compiler does not emit these operators.

The implementation currently calculates 49 windowed `f.*` facts.

---

## Event Processing & Reliability

Reliable event processing is essential for financial systems.

Night Watch implements several mechanisms to maintain consistent session state under duplicate, delayed, and concurrent event delivery.

### Event Sequencing

Every session maintains a `next_expected_seq` cursor.

Events received beyond the expected sequence are stored as `WAITING` and processed when their turn arrives.

### Idempotency

- Uses canonical JSON hashing.
- Enforces unique `(session_id, seq)` combinations.
- Identical duplicate requests reuse the original response.
- Different payloads for the same sequence return `409 PAYLOAD_MISMATCH`.

### Out-of-Order Handling

The system supports:

- Out-of-order event delivery.
- Missing sequence detection.
- Configurable gap timeout.
- Synthetic `GIVEN_UP` event records.
- Rejection of late events for sequences already given up.

### Concurrency Control

- Per-session database row locking using `SELECT ... FOR UPDATE`.
- Lease-based recovery for stalled event processing.
- Duplicate request coalescing.
- Configurable MySQL deadlock retries.
- Deterministic response persistence and replay.

---

## Financial Ledger & Hold Management

Night Watch maintains session-level financial state and records relevant financial operations.

### Balance Formula

```text
available_balance =
    opening_balance
    - reserved_balance
    - debits
    + credits
```

### Financial Operations

| Operation | Financial Effect |
|---|---|
| Approved money-out | Records a debit |
| Held transaction | Reserves funds |
| Declined transaction | Does not move funds |
| Money-in event | Credits the account |
| FRAUD verdict | Releases the hold |
| LEGIT verdict | Captures the hold |

The ledger provides an auditable record of financial activity.

---

## Database Design

The system uses MySQL 8 with InnoDB for transactional consistency and relational integrity.

Nine migrations create eight domain tables, in addition to Laravel's migrations table.

| Table | Purpose |
|---|---|
| `night_sessions` | Session state and event cursor |
| `session_accounts` | Account balances and customer relationships |
| `rulesets` | Compiled rulesets |
| `session_events` | Event history, sequencing, and idempotency |
| `account_holds` | Transaction hold lifecycle |
| `hold_hour_usage` | Hourly hold capacity tracking |
| `confirmed_fraud_counterparties` | Analyst-confirmed fraudulent counterparties |
| `ledger_entries` | Financial ledger and audit records |

Important database indexes are defined for event sequencing, feature resolution, ledger queries, and ruleset uniqueness.

Child tables use cascading deletion from `night_sessions`, while the active ruleset reference uses `ON DELETE SET NULL`.

---

## API Documentation

### Available Routes

| Method | Endpoint | Description |
|---|---|---|
| GET | `/` | Operational dashboard |
| GET | `/health` | Database health check |
| GET | `/up` | Laravel health endpoint |
| POST | `/decide` | Primary banking decision endpoint |
| GET | `/sessions` | Session listing |
| GET | `/sessions/{session}` | Session details and audit trail |
| GET | `/rulesets` | Compiled rulesets |
| GET | `/holds` | Transaction holds |
| GET | `/fraud` | Confirmed fraudulent counterparties |
| GET | `/ledger` | Ledger entries |
| GET | `/simulator` | Event simulator |
| POST | `/simulator/event` | Execute a single event |
| POST | `/simulator/night0` | Run Night 0 through the UI |

### Primary Decision Endpoint

```http
POST /decide
Content-Type: application/json
```

Every event requires the following envelope:

| Field | Requirement |
|---|---|
| `session_id` | Non-empty string |
| `seq` | Integer greater than or equal to 1 |
| `type` | Supported event type |
| `ts` | Event timestamp |
| `received_at` | Receiving timestamp |

### Supported Event Types

```text
SESSION_START
SESSION_END
RULES_UPDATE
ANALYST_VERDICT
LOGIN
DEVICE_CHANGE
SIM_SWAP
PASSWORD_RESET
BENEFICIARY_ADD
SALARY_CREDIT
REMITTANCE_IN
TRANSFER
MFS_CASHOUT
CARD_TXN
BILL_PAY
```

### Example: Session Start

**Request**

```json
{
  "session_id": "S-014",
  "seq": 1,
  "type": "SESSION_START",
  "ts": "2026-12-10T22:30:00+06:00",
  "received_at": "2026-12-10T22:30:00+06:00"
}
```

**Response**

```json
{
  "decision": "ACK",
  "reason_codes": ["NONE"],
  "matched_rules": [],
  "actions": []
}
```

### Example: Suspicious Transfer

**Response**

```json
{
  "decision": "HOLD",
  "reason_codes": ["ACCOUNT_TAKEOVER"],
  "matched_rules": ["R-ATO-03"],
  "actions": [],
  "balance_after": 65000,
  "facts": {
    "f.mins_since_sim_swap": 15,
    "counterparty.is_new": true,
    "f.out_count_10m": 0,
    "f.failed_logins_45m": 2
  },
  "explanation": "HOLD by R-ATO-03 (ACCOUNT_TAKEOVER); facts: f.mins_since_sim_swap=15, counterparty.is_new=true, f.out_count_10m=0, f.failed_logins_45m=2."
}
```

### API Error Responses

| HTTP Status | Error | Description |
|---|---|---|
| 400 | `MALFORMED_JSON` | Invalid JSON request |
| 400 | `MISSING_FIELD` | Required field is missing |
| 400 | `INVALID_FIELD` | Invalid type, range, enum, or timestamp |
| 400 | `UNKNOWN_TYPE` | Unsupported event type |
| 400 | `UNKNOWN_SESSION` | Session does not exist |
| 400 | `UNKNOWN_ACCOUNT` | Account does not exist |
| 409 | `STALE_SEQ` | Sequence is already given up or below the cursor |
| 409 | `PAYLOAD_MISMATCH` | Different payload for an existing sequence |
| 422 | `COMPILATION_FAILED` | Rule compilation failed |
| 500 | — | Unhandled server failure |

---

## Installation & Setup

### Prerequisites

- PHP 8.2+
- Composer 2
- MySQL 8.0
- PHP extensions required by Laravel and the project
- Optional: Docker and Docker Compose

> MySQL 8 is the supported database target. SQLite is not supported because the migrations use MySQL-specific features.

### 1. Clone the Repository

```bash
git clone https://github.com/YOUR_USERNAME/YOUR_REPOSITORY.git

cd YOUR_REPOSITORY
```

### 2. Install Dependencies

```bash
composer install
```

### 3. Configure Environment

```bash
cp .env.example .env
```

### 4. Generate Application Key

```bash
php artisan key:generate
```

### 5. Create Databases

Create the application and test databases in MySQL:

```sql
CREATE DATABASE night_watch
CHARACTER SET utf8mb4
COLLATE utf8mb4_0900_ai_ci;

CREATE DATABASE night_watch_test
CHARACTER SET utf8mb4
COLLATE utf8mb4_0900_ai_ci;
```

### 6. Configure Database Connection

Update the following values in `.env`:

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=night_watch
DB_USERNAME=root
DB_PASSWORD=
```

### 7. Run Migrations

```bash
php artisan migrate
```

**Important:** Do not run `php artisan migrate --seed`. The default seeder and factory reference a `users` table that does not have a migration in this project.

### 8. Start the Application

```bash
php artisan serve
```

Open the application:

| Service | URL |
|---|---|
| Night Watch Console | http://127.0.0.1:8000 |
| Database Health | http://127.0.0.1:8000/health |
| Laravel Health | http://127.0.0.1:8000/up |

---

## Environment Configuration

### Application Settings

```env
APP_NAME=NightWatch
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost

LOG_CHANNEL=stack
LOG_LEVEL=debug
BCRYPT_ROUNDS=12
```

### Night Watch Configuration

| Variable | Default | Description |
|---|---:|---|
| `NIGHTWATCH_LEASE_TTL_MS` | 15000 | Lease takeover threshold |
| `NIGHTWATCH_DEADLOCK_RETRIES` | 3 | MySQL deadlock retry count |
| `NIGHTWATCH_POLL_MIN_US` | 25000 | Minimum cursor polling delay |
| `NIGHTWATCH_POLL_MAX_US` | 40000 | Maximum cursor polling delay |

The test configuration in `phpunit.xml` uses the `night_watch_test` database on `127.0.0.1:3306` with the configured test credentials.

---

## Testing & Validation

Night Watch includes an automated test suite covering domain logic, event processing, financial operations, and application routes.

### Run Tests

```bash
php artisan test
```

### Latest Verified Test Results

| Metric | Result |
|---|---:|
| Test Classes | 18 |
| Unit Tests | 44 |
| Feature Tests | 56 |
| Total Test Methods | 100 |
| Assertions | 484 |
| Execution Time | 7.48 seconds |

**Latest verified result:**

```text
Tests:    100 passed (484 assertions)
Duration: 7.48s
```

### Test Coverage Areas

- Canonical JSON hashing.
- Dhaka time parsing and hour buckets.
- Deadlock classification and retry.
- Fact resolution and operator semantics.
- Replay plan ordering.
- Natural-language rule compilation.
- Full decision pipeline.
- Event validation and idempotency.
- Feature window boundaries.
- Lease recovery.
- Database schema, indexes, and types.
- Dashboard, simulator, and health routes.

---

## Night 0 Replay & Stress Testing

The project includes dedicated CLI commands for replaying a predefined banking event scenario and testing concurrent event processing.

### Night 0 Replay

```bash
php artisan night0:replay
```

The replay command loads the fixture from:

```text
docs/Night_Watch_Night_0.json
```

It groups event deliveries into waves, sends them concurrently, and checks the HTTP status and expected response bodies.

**Latest verified result:**

```text
PASS seq 1
PASS seq 2
PASS seq 3
PASS seq 4
PASS seq 5
PASS seq 6
PASS seq 7

Night 0 replay PASSED
Every graded field matched.
```

### Stress Testing

```bash
php artisan stress:run rush
```

Available scenarios:

| Scenario | Purpose |
|---|---|
| `rush` | Concurrent financial transfers |
| `multi-night` | Independent session processing |
| `ooo` | Out-of-order event delivery |
| `dropped-late` | Missing and late event handling |
| `coalesce` | Concurrent duplicate request handling |
| `mismatch` | Payload mismatch validation |
| `lease-recovery` | Recovery from stalled event processing |

### Verified Rush Scenario

The verified rush scenario tested 30 concurrent transfers against an account with 100,000 BDT.

```text
PASS approved exactly 10 (got 10)
PASS declined for insufficient funds: 20 (got 20)
PASS no error/other responses (got 0)
PASS available balance is non-negative (0)
PASS no leftover reservations (0)
PASS balance reconciles with approved debits

Scenario 'rush' PASSED.
```

> Stress tests using `--reset` delete all sessions. Run them only in disposable environments.

---

## Deployment

### Docker Compose

The repository includes a Docker-based environment with:

- Nginx
- PHP 8.2 FPM
- MySQL 8.0

Start the stack:

```bash
docker compose up -d --build
```

Check database health:

```bash
curl http://localhost:8000/health
```

Run Night 0 replay:

```bash
docker compose exec app php artisan night0:replay --base-url=http://web
```

Run the rush stress test:

```bash
docker compose exec app php artisan stress:run rush --base-url=http://web --reset
```

### Production Environment

Recommended deployment target:

- Linux server
- Nginx
- PHP 8.2 FPM
- MySQL 8
- HTTPS

Example deployment commands:

```bash
cp .env.production.example .env

php artisan key:generate

composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

php artisan migrate --force

php artisan optimize
```

The repository also includes deployment configuration artifacts under the `deploy/` directory.

> **Security Warning:** The current UI and API do not implement authentication or authorization. Do not expose the application or `/decide` endpoint publicly without adding appropriate access controls.

---

## User Interface

Night Watch includes a custom-built operational console designed around a premium cosmic galaxy and glassmorphism visual identity.

### Design Highlights

- Deep-space purple gradient background.
- Subtle galaxy and star-particle effects.
- Translucent glass panels.
- Custom dashboard components.
- Champagne-gold primary actions.
- Pink accent elements.
- Readable JSON syntax highlighting.
- Dedicated session, ledger, ruleset, fraud, and hold views.

### Console Pages

| Page | Functionality |
|---|---|
| Dashboard | Overview statistics and recent decisions |
| Sessions | Session listing and activity counts |
| Session Details | Full event and financial audit trail |
| Rulesets | Compiled fraud rules |
| Holds | Transaction hold monitoring |
| Fraud | Confirmed fraudulent counterparties |
| Ledger | Financial ledger inspection |
| Simulator | Night 0 replay and event simulation |

The console is primarily read-only, except for its simulator functionality.

---

## Project Structure

```text
app/
├── Console/
│   └── Commands/
│       ├── Night0ReplayCommand.php
│       └── StressCommand.php
│
├── Domain/
│   ├── Banking/
│   ├── Evaluation/
│   ├── Rules/
│   ├── Sessions/
│   └── Validation/
│
├── Http/
│   └── Controllers/
│
└── Support/

database/
└── migrations/

docs/
├── architecture/
├── DEPLOYMENT.md
├── STRESS_TESTING.md
├── Night_Watch_Night_0.json
├── Night_Watch_Problem_Statement.pdf
└── Night_Watch_Rule_Language.pdf

deploy/
├── nginx/
├── php-fpm/
├── php/
├── mysql/
└── deploy.sh

public/
└── css/
    └── nightwatch.css

resources/
└── views/
```

---

## Known Limitations

The following limitations are important when running or deploying the current implementation:

1. Authentication and authorization are not implemented.
2. The UI does not support pagination.
3. The simulator's full Night 0 action sends events sequentially; use `night0:replay` for concurrency validation.
4. True multi-worker concurrency requires Docker/FPM or multiple PHP server processes.
5. SQLite is not supported.
6. The default database seeder and factory reference a missing `users` table migration.
7. The natural-language compiler does not currently emit every operator supported by the evaluator.
8. The operational UI does not have live auto-refresh.
9. The test database configuration is defined in `phpunit.xml` and may need adjustment for different environments.

---

## Documentation

Additional technical documentation is available in the `docs/` directory.

| Document | Description |
|---|---|
| `01-requirements-analysis.md` | Requirements analysis |
| `02-system-architecture.md` | System architecture |
| `03-database-design.md` | Database design |
| `04-event-processing-design.md` | Event processing design |
| `05-rule-engine-design.md` | Rule engine design |
| `06-implementation-roadmap.md` | Implementation roadmap |
| `07-test-strategy.md` | Testing strategy |
| `08-final-decisions-and-open-questions.md` | Technical decisions and open questions |
| `DEPLOYMENT.md` | Deployment documentation |
| `STRESS_TESTING.md` | Stress testing documentation |

---

## License

The project currently declares the MIT License in `composer.json`.

A standalone `LICENSE` file should be added to the repository before publishing if one is not already present.

---

## Project Highlights

Night Watch demonstrates practical engineering approaches to several challenging backend problems:

- Deterministic financial decision-making.
- Rule compilation and evaluation.
- Stateful event-driven processing.
- Idempotency and concurrency control.
- Financial ledger integrity.
- Transaction reservation and recovery.
- Reproducible testing and event replay.
- Modular Laravel application architecture.

**Night Watch — Building a more reliable approach to banking fraud detection.**
