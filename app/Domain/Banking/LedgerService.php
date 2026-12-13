<?php

namespace App\Domain\Banking;

use Illuminate\Support\Facades\DB;

final class LedgerService
{
    public function credit(string $sessionId, int $seq, string $accountId, int $amount): int
    {
        $account = $this->lockAccount($sessionId, $accountId);
        $available = (int) $account->available_balance + $amount;
        DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->update(['available_balance' => $available]);

        $this->append($sessionId, $seq, $accountId, 'CREDIT', $amount, $available);

        return $available;
    }

    public function debit(string $sessionId, int $seq, string $accountId, int $amount): int
    {
        $account = $this->lockAccount($sessionId, $accountId);
        $available = (int) $account->available_balance - $amount;
        DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->update(['available_balance' => $available]);

        $this->append($sessionId, $seq, $accountId, 'DEBIT', $amount, $available);

        return $available;
    }

    public function reserveHold(
        string $sessionId,
        int $seq,
        string $accountId,
        int $amount,
        string $eventType,
        ?string $rail,
        ?string $counterpartyAccountId,
        string $dhakaHourBucket,
    ): int {
        $account = $this->lockAccount($sessionId, $accountId);
        $available = (int) $account->available_balance - $amount;
        $reserved = (int) $account->reserved_balance + $amount;
        DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->update(['available_balance' => $available, 'reserved_balance' => $reserved]);

        DB::table('account_holds')->insert([
            'session_id' => $sessionId,
            'seq' => $seq,
            'account_id' => $accountId,
            'event_type' => $eventType,
            'rail' => $rail,
            'counterparty_account_id' => $counterpartyAccountId,
            'amount' => $amount,
            'dhaka_hour_bucket' => $dhakaHourBucket,
            'status' => 'OPEN',
            'resolved_by_seq' => null,
        ]);

        $this->append($sessionId, $seq, $accountId, 'HOLD_RESERVE', $amount, $available);

        return $available;
    }

    public function releaseHold(string $sessionId, int $seq, string $accountId, int $amount): int
    {
        $account = $this->lockAccount($sessionId, $accountId);
        $available = (int) $account->available_balance + $amount;
        $reserved = max(0, (int) $account->reserved_balance - $amount);
        DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->update(['available_balance' => $available, 'reserved_balance' => $reserved]);

        $this->append($sessionId, $seq, $accountId, 'HOLD_RELEASE', $amount, $available);

        return $available;
    }

    public function captureHold(string $sessionId, int $seq, string $accountId, int $amount): int
    {
        $account = $this->lockAccount($sessionId, $accountId);
        $available = (int) $account->available_balance;
        $reserved = max(0, (int) $account->reserved_balance - $amount);
        DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->update(['reserved_balance' => $reserved]);

        $this->append($sessionId, $seq, $accountId, 'HOLD_CAPTURE', $amount, $available);

        return $available;
    }

    public function freeze(string $sessionId, string $accountId, int $seq): void
    {
        DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->update(['is_frozen' => 1, 'frozen_at_seq' => $seq]);
    }

    private function lockAccount(string $sessionId, string $accountId): object
    {
        $account = DB::table('session_accounts')
            ->where('session_id', $sessionId)
            ->where('account_id', $accountId)
            ->lockForUpdate()
            ->first();

        if ($account === null) {
            throw new \RuntimeException("Session account {$accountId} not found in {$sessionId}");
        }

        return $account;
    }

    private function append(string $sessionId, int $seq, string $accountId, string $entryType, int $amount, int $availableAfter): void
    {
        DB::table('ledger_entries')->insert([
            'session_id' => $sessionId,
            'seq' => $seq,
            'account_id' => $accountId,
            'entry_type' => $entryType,
            'amount' => $amount,
            'available_balance_after' => $availableAfter,
        ]);
    }
}
