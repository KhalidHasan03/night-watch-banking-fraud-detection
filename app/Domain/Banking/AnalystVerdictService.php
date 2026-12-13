<?php

namespace App\Domain\Banking;

use Illuminate\Support\Facades\DB;

final class AnalystVerdictService
{
    public function __construct(private readonly LedgerService $ledger)
    {
    }

    public function apply(string $sessionId, int $verdictSeq, int $refSeq, string $verdict): void
    {
        $ref = DB::table('session_events')
            ->where('session_id', $sessionId)
            ->where('seq', $refSeq)
            ->first();

        if ($ref === null) {
            return;
        }

        if (
            $verdict === 'FRAUD'
            && $ref->status === 'COMPLETED'
            && $ref->event_type === 'TRANSFER'
            && is_string($ref->counterparty_account_id)
            && $ref->counterparty_account_id !== ''
        ) {
            DB::table('confirmed_fraud_counterparties')->insertOrIgnore([
                'session_id' => $sessionId,
                'counterparty_account_id' => $ref->counterparty_account_id,
                'confirmed_by_seq' => $verdictSeq,
            ]);
        }

        if ($ref->status !== 'COMPLETED' || $ref->decision !== 'HOLD') {
            return;
        }

        $hold = DB::table('account_holds')
            ->where('session_id', $sessionId)
            ->where('seq', $refSeq)
            ->lockForUpdate()
            ->first();

        if ($hold === null || $hold->status !== 'OPEN') {
            return;
        }

        if ($verdict === 'FRAUD') {
            $this->ledger->releaseHold($sessionId, $verdictSeq, (string) $hold->account_id, (int) $hold->amount);
            DB::table('account_holds')
                ->where('session_id', $sessionId)
                ->where('seq', $refSeq)
                ->update(['status' => 'RELEASED_FRAUD', 'resolved_by_seq' => $verdictSeq]);

            return;
        }

        $this->ledger->captureHold($sessionId, $verdictSeq, (string) $hold->account_id, (int) $hold->amount);

        if (
            $ref->event_type === 'TRANSFER'
            && $ref->rail === 'INTERNAL'
            && is_string($ref->counterparty_account_id)
            && $ref->counterparty_account_id !== ''
        ) {
            $this->ledger->credit($sessionId, $verdictSeq, $ref->counterparty_account_id, (int) $hold->amount);
        }

        DB::table('account_holds')
            ->where('session_id', $sessionId)
            ->where('seq', $refSeq)
            ->update(['status' => 'CAPTURED_LEGIT', 'resolved_by_seq' => $verdictSeq]);
    }
}
