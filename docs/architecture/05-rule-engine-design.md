# 05 — Rule Engine Design (Compiler & Evaluator)

---

## 1. Architectural Separation: Compiler vs. Evaluator

The rule compiler and rule evaluator are **strictly decoupled**:
- **`RuleCompiler`** runs **only** on `SESSION_START` and `RULES_UPDATE`. It translates spoken-English rule `text` into a canonical JSON AST + `required_facts` manifest and persists it in `rulesets`. It has zero access to transaction history or balances.
- **`RuleEvaluator`** runs **only** on money-out events reaching Step 4 of the decision pipeline. It loads the already-compiled AST from `rulesets`, asks `FactResolver` and `FeatureCalculator` to compute `required_facts`, and executes the pure condition tree without parsing English.

```mermaid
flowchart LR
    subgraph Compile Time ["Compile Time (SESSION_START / RULES_UPDATE)"]
        TXT["English Rule Text"] --> OS["OutcomeSplitter"]
        OS --> LEX["Quote-Aware Tokenizer"]
        LEX --> PAR["Recursive-Descent Condition Parser"]
        PAR --> KWR["KeywordRegistry Linker"]
        KWR --> AST["Canonical AST JSON + required_facts"]
        AST -->|"Fail -> 422"| ERR["CompilationException"]
    end

    subgraph Eval Time ["Eval Time (Money-Out Step 4)"]
        AST -.-> EV["RuleEvaluator"]
        EVT["Current Event"] --> FR["FactResolver"]
        HIST["session_events History"] --> FC["FeatureCalculator"]
        FR --> MAP["facts Map"]
        FC --> MAP
        MAP --> EV
        EV --> OUT["decision, reason_codes, matched_rules, freeze, facts, explanation"]
    end
```

---

## 2. English Rule Compiler (`RuleCompiler`)

### 2.1 Why a Deterministic Parser (No LLM API)?
Per `Rule Language §1.7`, the risk desk uses a constrained, unambiguous English grammar with fixed boundary phrases, explicit grouping markers, exact quoted literals, and exact outcome phrases. A deterministic PHP parser:
- Compiles rulesets purely in-process with zero external I/O, well within the 8-second request timeout.
- Eliminates network latency, external API downtime during the 48-hour evaluation window, and LLM hallucination risk.

### 2.2 Compilation Stages

#### Stage 1: Outcome / Condition Splitting (`OutcomeSplitter`)
Every rule text contains one condition and one complete outcome + stop clause, in either order (`Rule Language §1.7` examples):
- **Condition-first**: `"If <condition>, then <outcome_and_stop>."` or `"When <condition>, <outcome_and_stop>."`
- **Outcome-first**: `"<outcome> when <condition>. <stop_sentence>."` or `"<outcome> if <condition>, and <stop>."`

The splitter locates the outcome clause (anchored on `"approve it"`, `"hold it"`, `"decline it"` + reason + optional `"and freeze the account"` + stop phrase `"don't check any further rules"` / `"keep checking the rest"`) and extracts:
- `then.decision`: `APPROVE` | `HOLD` | `DECLINE`
- `then.reason`: `ACCOUNT_TAKEOVER` | `MULE_ACTIVITY` | `SOCIAL_ENGINEERING_SCAM` | `CARD_TESTING` | `DORMANT_REACTIVATION` | `NONE`
- `then.freeze`: `true` if `"freeze the account"` is present (only valid on `DECLINE`), else `false`
- `stop`: `true` if `"don't check any further rules"` (or `"do not check any further rules"`), `false` if `"keep checking the rest"`
- `conditionText`: the remaining condition prose.

#### Stage 2: Quote-Aware Tokenization (`RuleTokenizer`)
Tokenizes `conditionText` while strictly preserving double-quoted literals (`"..."`) containing Bangla, Banglish, English, punctuation, and exact spacing/casing:
- `QUOTED_STRING`: Exact inner string (unescaped if escaped quotes exist).
- `NUMBER`: Optional `-` followed by ASCII digits (`-?[0-9]+`), parsed as 64-bit integer.
- `BOOLEAN`: `true` / `false` (outside quotes).
- `NULL`: `null` (outside quotes).
- `PUNCT` / `WORD`: Normalized lowercase prose tokens for grammar matching (never mutating `QUOTED_STRING`).

#### Stage 3: Recursive-Descent Condition Parser (`ConditionParser`)
Parses `conditionText` into the canonical AST (`all`, `any`, `not`, `leaf`) up to the spec limit of 5+ nesting levels:
- **Empty Groups**:
  - `"all of an empty list of conditions are met, which is always true"` -> `{"all": []}`
  - `"any of an empty list of conditions is met, which is never true"` -> `{"any": []}`
- **Negation (`not`)**:
  - `"it is not the case that <subcondition>"` -> `{"not": <subcondition>}`
- **Combinators (`all` / `any`)**:
  - Binary & prefix forms: `"both <c1> and <c2>"`, `"either <c1> or <c2>"`, `"on top of both of those <c>"`, `"all of these: <c1>, <c2>, ... and <ck>"`, `"any one of these: <c1>, <c2>, ... or <ck>"`, `"<N> things: <c1>, ..."` (coupled with `"when"`, `"all"`, `"any"`).
  - Top-level implicit conjunction when multiple comma/and-separated clauses are chained at the same nesting level under `"both ... and ..."` or `"three things come together: ..."`.
- **Leaf Predicate**:
  - `<subject_phrase> <operator_phrase> <value_phrase>`
  - Operator phrase matching (`Rule Language §1.7`):
    - `is_missing`: `"is missing or null"`
    - `gte`: `"is <N> or more"`, `"is at least <N>"`, `"<N> or more"`, `"at least <N>"`
    - `lte`: `"is <N> or less"`, `"is no more than <N>"`, `"<N> or less"`, `"no more than <N>"`
    - `gt`: `"is more than <N>"`, `"more than <N>"`
    - `lt`: `"is less than <N>"`, `"less than <N>"`
    - `contains_any`: `"contains any of these, ignoring case: <list>"`
    - `in`: `"is one of: <list>"`, `"is one of <list>"` (including `"one of an empty list of values, which is never true"` -> `[]`)
    - `neq`: `"is not equal to <val>"`, `"is something other than <val>"`
    - `not_in`: `"is none of these: <list>"`, `"is none of: <list>"`, `"is none of <list>"` (including empty list)
    - `eq`: `"is equal to <val>"`, `"equals <val>"`, `"is <val>"` (or implicit boolean phrasing like `"it's a transfer"`, `"the payee is new"`, `"the login failed"`, `"is confirmed fraud"` -> `eq true` / `eq "TRANSFER"`!)
  - **Typed Value Phrases**:
    - `"the number <N>"` -> integer `N` (even if fact is boolean/string, preserving type mismatch behavior!)
    - `"the string \"<S>\""` -> string `S`
    - Plain enum mapping (e.g., `"sent by RTGS"` -> `event.rail eq "RTGS"`, `"elderly customers"` -> `event.customer.segment eq "ELDERLY"`, `"aged 60 or more"` -> `event.customer.age_band eq "60+"`, `"a transfer"` -> `event.type eq "TRANSFER"`).

#### Stage 4: Phrase-to-Keyword Linker (`KeywordRegistry`)
Maps every subject phrase to an exact keyword from `Rule Language §2`:
1. **Direct Event Fields (`event.*`)**: All 36 event fields (`event.type`, `event.amount`, `event.customer.segment`, `event.memo`, `event.counterparty.first_seen`, etc.).
2. **Built-in Facts (8)**: `account.balance`, `txn.hour`, `txn.geo_is_home`, `txn.amount_pct_of_monthly_avg`, `counterparty.is_new`, `counterparty.first_seen_days`, `counterparty.confirmed_fraud`, `counterparty.mins_since_beneficiary_add`.
3. **Historical Features (39)**: Matched by semantic signature `(metric_kind, target_event_types, key, filter, window_minutes, inclusive_current)`:
   - Example: `(count, [TRANSFER, MFS_CASHOUT, CARD_TXN, BILL_PAY], account_id, none, N in {10,15,20,25,30}, false)` -> `f.out_count_{N}m`.
   - Example: `(count, [LOGIN], customer.id, success=false, N in {20,30,45,60}, false)` -> `f.failed_logins_{N}m`.
4. **Undefined Concepts (`Rule Language §1.6 item 5`)**:
   - If a valid leaf compares an unrecognized concept (e.g., `"the customer's risk score"` or an unsupported window like `f.out_count_5m`), do **NOT** fail with `422`! Emit `{"fact": "__unsupported:<slug>", "op": ..., "value": ...}` so the evaluator treats it as a missing fact (`null`) and omits it from graded `facts` (`Problem Statement §8.2`).

### 2.3 Compilation Failure Handling (`422`)
- `RuleCompiler` throws `CompilationException` **only** if a rule cannot be structurally parsed (missing/unrecognized outcome or stop clause, unbalanced grouping, unparseable operator/value).
- When `CompilationException` occurs:
  - Return HTTP `422 {"error":"COMPILATION_FAILED"}`.
  - Store `status = 'FAILED_COMPILATION'`, `http_status = 422` on `session_events` so duplicate deliveries return `422`.
  - Advance `next_expected_seq` (the event took its turn).
  - If `SESSION_START`: create `night_sessions` with `active_ruleset_id = NULL`, `default_decision`/`default_reason` from `config.rules.default` (or `APPROVE`/`NONE`), and `session_accounts` initialized (`Rule Language §1.8`).
  - If `RULES_UPDATE`: keep `night_sessions.active_ruleset_id` unchanged.

---

## 3. Compiled Rule Representation & Manifest

Each compiled rule stored in `rulesets.compiled_rules_json`:
```json
{
  "id": "R-ATO-02",
  "priority": 10,
  "when": {
    "all": [
      { "fact": "f.mins_since_sim_swap", "op": "lte", "value": 60 },
      { "fact": "counterparty.is_new", "op": "eq", "value": true },
      {
        "any": [
          { "fact": "event.amount", "op": "gte", "value": 50000 },
          { "fact": "f.out_count_10m", "op": "gte", "value": 1 }
        ]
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
- **Sorting at Compile Time**: Filter `enabled === true`, sort by `priority ASC`, break ties via `strcmp($a['id'], $b['id'])` (UTF-8 byte comparison equals Unicode code-point order).
- **`required_facts_json`**: Deduplicated list of all leaf `fact` names across all `enabled === true` rules that start with `f.` or belong to the 8 built-in facts (excluding `event.*` and `__unsupported:*`).

---

## 4. Fact Resolver (`FactResolver`)

Given the current event, `available_balance` (from `session_accounts` before this event), `confirmed_fraud` flag (from `confirmed_fraud_counterparties`), and latest `BENEFICIARY_ADD` timestamp:

| Fact | Applicability | Exact Computation |
| :--- | :--- | :--- |
| `event.<path>` | Any event | Dotted lookup on raw JSON payload; absent or `null` -> missing (`null`). `""` is present. |
| `account.balance` | Money-out only | `session_accounts.available_balance` before applying this event. |
| `txn.hour` | Money-out only | Hour (`0..23`) of `event.ts` in `+06:00` Dhaka time. |
| `txn.geo_is_home` | Money-out with `geo` (`TRANSFER`, `MFS_CASHOUT`) | Strict equality `event.geo === event.customer.home_geo`; missing (`null`) on `CARD_TXN`, `BILL_PAY`, others. |
| `txn.amount_pct_of_monthly_avg` | Money-out only | `intdiv(amount * 100, max(1, customer.avg_monthly_out))` (exact integer floor for positive numbers). |
| `counterparty.is_new` | `TRANSFER` only | `event.counterparty.first_seen === null`. |
| `counterparty.first_seen_days` | `TRANSFER` only | Dhaka calendar date diff: `date(event.ts) - date(counterparty.first_seen)` in days; `null` if `first_seen === null`. |
| `counterparty.confirmed_fraud` | `TRANSFER` only | `true` if `confirmed_fraud_counterparties` has `(session_id, counterparty.account_id)`, else `false`. |
| `counterparty.mins_since_beneficiary_add` | `TRANSFER` only | `intdiv(ts_epoch - latest_beneficiary_add.ts_epoch, 60)` where `beneficiary_account_id === counterparty.account_id`; `null` if never added earlier. |

---

## 5. Feature Calculator (`FeatureCalculator`)

Computes only the `f.*` features listed in `ruleset.required_facts_json`:

### 5.1 Core Invariants (`Rule Language §1.6`)
1. **History Scope**: Only `session_events` in the same `session_id` with `status = 'COMPLETED'` and `seq < current.seq`, regardless of decision or ruleset version at that time.
2. **Missing Key Rule**: If the current event lacks a value (`absent` or `null`) for a feature's grouping key (`account_id`, `customer.id`, `card_id`, `device_id`, or `counterparty.account_id`), that feature evaluates to **`null`** (missing), even if default empty value would be `0`.
3. **Inclusive Time Window**: `[t - W * 60, t]` in Unix seconds (`ts_epoch BETWEEN t - W*60 AND t`).
4. **Minutes Since**: `intdiv(current.ts_epoch - target.ts_epoch, 60)` (`floor`), `null` if no qualifying earlier event exists.
5. **Current Event Inclusion**:
   - **Included if qualifying**: `f.agents_90m`, `f.card_max_120m`, `f.cp_senders_30m`, `f.out_sum_30m_inc`, `f.senders_15m`, `f.senders_to_cp_60m`.
   - **Excluded**: All other 33 features.
6. **Latest-Event Null Semantics**: For `f.last_memo`, `f.last_out_memo`, `f.last_reset_method`, `f.new_device`, inspect **only** the single latest qualifying earlier event (`ORDER BY seq DESC LIMIT 1`); if that event lacks the field (`null`), return `null` (do not fall back to older events).

### 5.2 Query Optimization
Group requested features by entity key (`account_id`, `customer_id`, `card_id`, `device_id`, `counterparty_account_id`) and fetch the matching slice over the maximum requested window (`<= 120 min`, or latest row for `mins_since_*`/`last_*`) in **at most 1–3 indexed queries per event**, then compute all requested aggregations in PHP memory. This eliminates N+1 queries even when a ruleset reads 15 features.

---

## 6. Rule Evaluator & Operator Semantics

### 6.1 Condition & Operator Evaluation
- **Missing & Type Check**:
  - For `is_missing`: returns `true` iff `$factValue === null` (absent or null).
  - For all other operators (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `in`, `not_in`, `contains_any`): if `$factValue === null`, return **`false`**.
- **Strict JSON Types**:
  - `eq` / `neq`: `$factValue === $ruleValue` (strict PHP `===`: `true !== 1`, `"7000" !== 7000`, case-sensitive, no trimming). Return `false` if types differ (even for `neq`!).
  - `gt` / `gte` / `lt` / `lte`: `$factValue` and `$ruleValue` must both be `int` (not `bool`, not `string`). Compare with `>`, `>=`, `<`, `<=`.
  - `in` / `not_in`: `$ruleValue` is array. Match using strict `===` element-by-element (`in_array($factValue, $ruleValue, true)`). Empty array: `in` = `false`, `not_in` = `true`.
  - `contains_any`: `$factValue` must be `string`, `$ruleValue` must be array of `string`. Normalize both with `Normalizer::normalize($s, Normalizer::FORM_C)` + `mb_strtolower(..., 'UTF-8')`. Return `true` if any normalized element is a substring (`str_contains`, where `""` matches any string). Empty array -> `false`.
- **Boolean Combinators**:
  - `all`: `true` if every child is `true` (empty -> `true`).
  - `any`: `true` if at least one child is `true` (empty -> `false`).
  - `not`: `!eval($child)`.

### 6.2 Rule Ordering, Stop Behavior & Outcome Aggregation
1. Pre-compute `facts` dictionary for all keys in `required_facts_json` (in order, `null` for missing).
2. Iterate compiled enabled rules in `(priority ASC, id code-point ASC)` order:
   - Evaluate `rule.when`.
   - If `true`:
     - Append `rule.id` to `matched_rules`.
     - Record `rule.then` (`decision`, `reason`, `freeze`).
     - If `rule.stop === true`: `break` loop immediately.
3. **Final Outcome**:
   - If `matched_rules` is empty: use `ruleset.default` (`decision`, `reason`), `reason_codes = [default.reason]`, `freeze = false`.
   - If one rule matched: use its `decision`, `[reason]`, `freeze`.
   - If multiple rules matched (`stop: false` followed by another match):
     - **Unresolved Specification Ambiguity**: The official PDFs do not explicitly define multi-match decision conflict resolution (`DECLINE > HOLD > APPROVE` vs. last-match-wins vs. first-match-wins) or `reason_codes` deduplication/`"NONE"` filtering.
     - **Proposed Default Strategy** (isolated in a single `OutcomeAggregator` helper so it can be adjusted immediately if clarified):
       - Decision precedence: `DECLINE > HOLD > APPROVE` (aligns with Step 6 *"The final decision is DECLINE and any matched DECLINE rule has `freeze: true`"*).
       - `reason_codes`: Distinct matched `reason` values in evaluation order (preserving first-seen order; omitting `"NONE"` if any fraud family reason matched, or `["NONE"]` if all matched reasons are `"NONE"`).
       - `freeze`: `true` iff final decision is `DECLINE` and at least one matched `DECLINE` rule had `freeze: true`.
4. **Explanation**: Deterministic human-readable summary naming the matched rule(s) or default, final decision, reason codes, and evaluated `facts` values.
