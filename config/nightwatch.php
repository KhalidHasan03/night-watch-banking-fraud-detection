<?php

return [
    'lease_ttl_ms' => (int) env('NIGHTWATCH_LEASE_TTL_MS', 15000),
    'deadlock_retries' => (int) env('NIGHTWATCH_DEADLOCK_RETRIES', 3),
    'poll_min_us' => (int) env('NIGHTWATCH_POLL_MIN_US', 25000),
    'poll_max_us' => (int) env('NIGHTWATCH_POLL_MAX_US', 40000),
];
