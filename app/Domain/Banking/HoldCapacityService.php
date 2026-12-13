<?php

namespace App\Domain\Banking;

use Illuminate\Support\Facades\DB;

final class HoldCapacityService
{
    public function usedCount(string $sessionId, string $dhakaHourBucket): int
    {
        $used = DB::table('hold_hour_usage')
            ->where('session_id', $sessionId)
            ->where('dhaka_hour_bucket', $dhakaHourBucket)
            ->value('used_count');

        return $used === null ? 0 : (int) $used;
    }

    public function increment(string $sessionId, string $dhakaHourBucket): int
    {
        DB::table('hold_hour_usage')->insertOrIgnore([
            'session_id' => $sessionId,
            'dhaka_hour_bucket' => $dhakaHourBucket,
            'used_count' => 0,
        ]);

        DB::table('hold_hour_usage')
            ->where('session_id', $sessionId)
            ->where('dhaka_hour_bucket', $dhakaHourBucket)
            ->increment('used_count');

        return $this->usedCount($sessionId, $dhakaHourBucket);
    }
}
