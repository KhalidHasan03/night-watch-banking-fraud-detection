@props(['value', 'kind' => 'auto'])
@php
    $v = (string) $value;
    $map = [
        'APPROVE' => 'good', 'HOLD' => 'warn', 'DECLINE' => 'bad', 'ACK' => 'info',
        'ACTIVE' => 'good', 'ENDED' => 'muted',
        'COMPLETED' => 'good', 'WAITING' => 'warn', 'FAILED_COMPILATION' => 'bad', 'GIVEN_UP' => 'warn',
        'OPEN' => 'warn', 'RELEASED_FRAUD' => 'bad', 'CAPTURED_LEGIT' => 'good',
        'COMPILED' => 'good', 'FAILED' => 'bad',
        'CREDIT' => 'good', 'DEBIT' => 'bad', 'HOLD_RESERVE' => 'warn', 'HOLD_RELEASE' => 'info', 'HOLD_CAPTURE' => 'violet',
        'FRAUD' => 'bad', 'LEGIT' => 'good',
        'TRANSFER' => 'info', 'MFS_CASHOUT' => 'violet', 'CARD_TXN' => 'warn', 'BILL_PAY' => 'muted',
        'LOGIN' => 'info', 'SIM_SWAP' => 'bad', 'DEVICE_CHANGE' => 'violet', 'PASSWORD_RESET' => 'warn',
        'BENEFICIARY_ADD' => 'info', 'SALARY_CREDIT' => 'good', 'REMITTANCE_IN' => 'good',
        'SESSION_START' => 'info', 'SESSION_END' => 'muted', 'RULES_UPDATE' => 'violet', 'ANALYST_VERDICT' => 'warn',
    ];
    $cls = $kind !== 'auto' ? $kind : ($map[$v] ?? 'muted');
@endphp
<span class="badge b-{{ $cls }}">{{ $v === '' ? '—' : $v }}</span>
