<?php

namespace App\Domain\Validation;

use App\Support\DhakaClock;
use InvalidArgumentException;

final class EventValidator
{
    /** @var list<string> */
    private const TYPES = [
        'SESSION_START', 'SESSION_END', 'RULES_UPDATE', 'ANALYST_VERDICT',
        'LOGIN', 'DEVICE_CHANGE', 'SIM_SWAP', 'PASSWORD_RESET', 'BENEFICIARY_ADD',
        'SALARY_CREDIT', 'REMITTANCE_IN', 'TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY',
    ];

    private const MONEY_TYPES = ['SALARY_CREDIT', 'REMITTANCE_IN', 'TRANSFER', 'MFS_CASHOUT', 'CARD_TXN', 'BILL_PAY'];
    private const SEGMENTS = ['STUDENT', 'SALARIED', 'BUSINESS', 'ELDERLY', 'EXPAT_FAMILY', 'GENERAL'];
    private const AGE_BANDS = ['18-25', '26-35', '36-45', '46-59', '60+'];
    private const RAILS = ['NPSB', 'BEFTN', 'RTGS', 'INTERNAL'];
    private const ENTRY_MODES = ['ONLINE', 'POS'];
    private const VERDICTS = ['FRAUD', 'LEGIT'];

    /**
     * @return array<string,mixed>
     */
    public function parseAndValidate(string $rawBody, ?bool $sessionExists, ?\Closure $accountExists = null): array
    {
        $event = $this->parseJsonObject($rawBody);
        $this->validateEnvelope($event);

        $type = $event['type'];
        if (!in_array($type, self::TYPES, true)) {
            throw new EventValidationException('UNKNOWN_TYPE');
        }

        if ($type !== 'SESSION_START') {
            if ($sessionExists !== true) {
                throw new EventValidationException('UNKNOWN_SESSION');
            }
        }

        $this->validateTypeSpecific($event);

        if (in_array($type, self::MONEY_TYPES, true)) {
            $this->validateMoneyAccounts($event, $accountExists);
        }

        return $event;
    }

    /**
     * @return array<string,mixed>
     */
    private function parseJsonObject(string $rawBody): array
    {
        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new EventValidationException('MALFORMED_JSON');
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new EventValidationException('MALFORMED_JSON');
        }
        return $decoded;
    }

    /**
     * @param array<string,mixed> $event
     */
    private function validateEnvelope(array $event): void
    {
        $this->requireString($event, 'session_id');
        if (($event['session_id'] ?? '') === '') {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireInt($event, 'seq');
        if ($event['seq'] < 1) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireString($event, 'type');
        $this->requireTimestamp($event, 'ts');
        $this->requireTimestamp($event, 'received_at');
    }

    /**
     * @param array<string,mixed> $event
     */
    private function validateTypeSpecific(array $event): void
    {
        $type = $event['type'];
        match ($type) {
            'SESSION_START' => $this->validateSessionStart($event),
            'SESSION_END' => null,
            'RULES_UPDATE' => $this->validateRulesUpdate($event),
            'ANALYST_VERDICT' => $this->validateAnalystVerdict($event),
            'LOGIN' => $this->validateLogin($event),
            'DEVICE_CHANGE' => $this->validateDeviceChange($event),
            'SIM_SWAP' => $this->validateSimSwap($event),
            'PASSWORD_RESET' => $this->validatePasswordReset($event),
            'BENEFICIARY_ADD' => $this->validateBeneficiaryAdd($event),
            'SALARY_CREDIT' => $this->validateSalaryCredit($event),
            'REMITTANCE_IN' => $this->validateRemittanceIn($event),
            'TRANSFER' => $this->validateTransfer($event),
            'MFS_CASHOUT' => $this->validateMfsCashout($event),
            'CARD_TXN' => $this->validateCardTxn($event),
            'BILL_PAY' => $this->validateBillPay($event),
            default => throw new EventValidationException('UNKNOWN_TYPE'),
        };
    }

    /** @param array<string,mixed> $event */
    private function validateSessionStart(array $event): void
    {
        $config = $this->requireObject($event, 'config');
        $this->requireTimestampValue($config, 'night_start', 'config.night_start');
        $this->requireTimestampValue($config, 'night_end', 'config.night_end');
        $this->requireIntValue($config, 'hold_capacity_per_hour', 'config.hold_capacity_per_hour');
        if ($config['hold_capacity_per_hour'] < 0) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireIntValue($config, 'gap_timeout_ms', 'config.gap_timeout_ms');
        if ($config['gap_timeout_ms'] < 0) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $accounts = $this->requireList($config, 'accounts', 'config.accounts');
        foreach ($accounts as $acc) {
            if (!is_array($acc) || array_is_list($acc)) {
                throw new EventValidationException('INVALID_FIELD');
            }
            $this->requireStringValue($acc, 'account_id', 'config.accounts.account_id');
            $this->requireStringValue($acc, 'customer_id', 'config.accounts.customer_id');
            $this->requireIntValue($acc, 'balance', 'config.accounts.balance');
            if ($acc['balance'] < 0) {
                throw new EventValidationException('INVALID_FIELD');
            }
        }
        $rules = $this->requireObject($config, 'rules');
        $this->validateRuleset($rules);
    }

    /** @param array<string,mixed> $rules */
    private function validateRuleset(array $rules): void
    {
        $this->requireStringValue($rules, 'version', 'rules.version');
        $default = $this->requireObject($rules, 'default');
        $this->requireStringValue($default, 'decision', 'rules.default.decision');
        $this->requireStringValue($default, 'reason', 'rules.default.reason');
        if (!in_array($default['decision'], ['APPROVE', 'HOLD', 'DECLINE'], true)) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $ruleList = $this->requireList($rules, 'rules', 'rules.rules');
        foreach ($ruleList as $rule) {
            if (!is_array($rule) || array_is_list($rule)) {
                throw new EventValidationException('INVALID_FIELD');
            }
            $this->requireStringValue($rule, 'id', 'rules.rules.id');
            $this->requireIntValue($rule, 'priority', 'rules.rules.priority');
            $this->requireBoolValue($rule, 'enabled', 'rules.rules.enabled');
            $this->requireStringValue($rule, 'text', 'rules.rules.text');
        }
    }

    /** @param array<string,mixed> $event */
    private function validateRulesUpdate(array $event): void
    {
        $rules = $this->requireObject($event, 'rules');
        $this->validateRuleset($rules);
    }

    /** @param array<string,mixed> $event */
    private function validateAnalystVerdict(array $event): void
    {
        $this->requireInt($event, 'ref_seq');
        if ($event['ref_seq'] < 1) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireString($event, 'verdict');
        if (!in_array($event['verdict'], self::VERDICTS, true)) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $event */
    private function validateLogin(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'device_id');
        $this->requireString($event, 'geo');
        $this->requireBool($event, 'success');
    }

    /** @param array<string,mixed> $event */
    private function validateDeviceChange(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'old_device_id');
        $this->requireString($event, 'new_device_id');
    }

    /** @param array<string,mixed> $event */
    private function validateSimSwap(array $event): void
    {
        $this->requireCustomer($event);
    }

    /** @param array<string,mixed> $event */
    private function validatePasswordReset(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'device_id');
        $this->requireString($event, 'method');
    }

    /** @param array<string,mixed> $event */
    private function validateBeneficiaryAdd(array $event): void
    {
        $this->requireCustomer($event);
        $b = $this->requireObject($event, 'beneficiary');
        $this->requireStringValue($b, 'account_id', 'beneficiary.account_id');
        $this->requireStringValue($b, 'bank', 'beneficiary.bank');
        $this->requireStringValue($b, 'name', 'beneficiary.name');
    }

    /** @param array<string,mixed> $event */
    private function validateSalaryCredit(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'account_id');
        $this->requirePositiveAmount($event);
        $this->requireString($event, 'source');
    }

    /** @param array<string,mixed> $event */
    private function validateRemittanceIn(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'account_id');
        $this->requirePositiveAmount($event);
        $this->requireString($event, 'source_country');
    }

    /** @param array<string,mixed> $event */
    private function validateTransfer(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'account_id');
        $this->requirePositiveAmount($event);
        $this->requireString($event, 'rail');
        if (!in_array($event['rail'], self::RAILS, true)) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireString($event, 'device_id');
        $this->requireString($event, 'geo');
        $cp = $this->requireObject($event, 'counterparty');
        $this->requireStringValue($cp, 'account_id', 'counterparty.account_id');
        $this->requireStringValue($cp, 'bank', 'counterparty.bank');
        $this->requireStringValue($cp, 'name', 'counterparty.name');
        if (!array_key_exists('first_seen', $cp)) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if ($cp['first_seen'] !== null) {
            if (!is_string($cp['first_seen'])) {
                throw new EventValidationException('INVALID_FIELD');
            }
            $this->assertDate($cp['first_seen']);
        }
        $this->validateOptionalMemo($event);
    }

    /** @param array<string,mixed> $event */
    private function validateMfsCashout(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'account_id');
        $this->requirePositiveAmount($event);
        $this->requireString($event, 'agent_id');
        $this->requireString($event, 'geo');
        $this->validateOptionalMemo($event);
    }

    /** @param array<string,mixed> $event */
    private function validateCardTxn(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'account_id');
        $this->requirePositiveAmount($event);
        $this->requireString($event, 'card_id');
        $m = $this->requireObject($event, 'merchant');
        $this->requireStringValue($m, 'id', 'merchant.id');
        $this->requireStringValue($m, 'category', 'merchant.category');
        $this->requireStringValue($m, 'country', 'merchant.country');
        $this->requireString($event, 'entry_mode');
        if (!in_array($event['entry_mode'], self::ENTRY_MODES, true)) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $event */
    private function validateBillPay(array $event): void
    {
        $this->requireCustomer($event);
        $this->requireString($event, 'account_id');
        $this->requirePositiveAmount($event);
        $this->requireString($event, 'biller_category');
    }

    /** @param array<string,mixed> $event */
    private function validateMoneyAccounts(array $event, ?\Closure $accountExists): void
    {
        if ($accountExists === null) {
            return;
        }
        $accountId = $event['account_id'] ?? null;
        if (!is_string($accountId) || !$accountExists($accountId)) {
            throw new EventValidationException('UNKNOWN_ACCOUNT');
        }
        if (($event['type'] ?? null) === 'TRANSFER' && ($event['rail'] ?? null) === 'INTERNAL') {
            $cp = $event['counterparty']['account_id'] ?? null;
            if (!is_string($cp) || !$accountExists($cp)) {
                throw new EventValidationException('UNKNOWN_ACCOUNT');
            }
        }
    }

    /** @param array<string,mixed> $event */
    private function requireCustomer(array $event): void
    {
        $c = $this->requireObject($event, 'customer');
        $this->requireStringValue($c, 'id', 'customer.id');
        $this->requireStringValue($c, 'segment', 'customer.segment');
        if (!in_array($c['segment'], self::SEGMENTS, true)) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireStringValue($c, 'age_band', 'customer.age_band');
        if (!in_array($c['age_band'], self::AGE_BANDS, true)) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireIntValue($c, 'account_age_days', 'customer.account_age_days');
        $this->requireIntValue($c, 'last_active_days', 'customer.last_active_days');
        $this->requireIntValue($c, 'avg_monthly_out', 'customer.avg_monthly_out');
        if ($c['account_age_days'] < 0 || $c['last_active_days'] < 0 || $c['avg_monthly_out'] < 0) {
            throw new EventValidationException('INVALID_FIELD');
        }
        $this->requireStringValue($c, 'home_geo', 'customer.home_geo');
    }

    /** @param array<string,mixed> $event */
    private function validateOptionalMemo(array $event): void
    {
        if (array_key_exists('memo', $event) && $event['memo'] !== null && !is_string($event['memo'])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requirePositiveAmount(array $arr): void
    {
        $this->requireInt($arr, 'amount');
        if ($arr['amount'] <= 0) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requireString(array $arr, string $key): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_string($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requireStringValue(array $arr, string $key, string $name): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_string($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requireInt(array $arr, string $key): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_int($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requireIntValue(array $arr, string $key, string $name): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_int($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requireBool(array $arr, string $key): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_bool($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /** @param array<string,mixed> $arr */
    private function requireBoolValue(array $arr, string $key, string $name): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_bool($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    /**
     * @param array<string,mixed> $arr
     * @return array<string,mixed>
     */
    private function requireObject(array $arr, string $key): array
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_array($arr[$key]) || array_is_list($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
        return $arr[$key];
    }

    /**
     * @param array<string,mixed> $arr
     * @return list<mixed>
     */
    private function requireList(array $arr, string $key, string $name): array
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_array($arr[$key]) || !array_is_list($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
        return $arr[$key];
    }

    /** @param array<string,mixed> $arr */
    private function requireTimestamp(array $arr, string $key): void
    {
        $this->requireString($arr, $key);
        $this->requireTimestampValue($arr, $key, $key);
    }

    /** @param array<string,mixed> $arr */
    private function requireTimestampValue(array $arr, string $key, string $name): void
    {
        if (!array_key_exists($key, $arr) || $arr[$key] === null) {
            throw new EventValidationException('MISSING_FIELD');
        }
        if (!is_string($arr[$key])) {
            throw new EventValidationException('INVALID_FIELD');
        }
        try {
            DhakaClock::parse($arr[$key]);
        } catch (InvalidArgumentException) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }

    private function assertDate(string $value): void
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone(DhakaClock::TIMEZONE));
        $errors = \DateTimeImmutable::getLastErrors();
        $hasErrors = ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0;
        if ($dt === false || $hasErrors || $dt->format('Y-m-d') !== $value) {
            throw new EventValidationException('INVALID_FIELD');
        }
    }
}