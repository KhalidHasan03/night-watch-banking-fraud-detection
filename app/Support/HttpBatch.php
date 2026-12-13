<?php

namespace App\Support;

final class HttpBatch
{
    /**
     * Send a batch of JSON POST requests concurrently and collect the responses.
     *
     * @param list<array{url?:string, path?:string, body:array<string,mixed>}> $requests
     * @return list<array{index:int, status:int, body:mixed, raw:string, latency_ms:int, error:string}>
     */
    public function send(string $baseUrl, array $requests, int $timeoutSeconds = 8, string $defaultPath = '/decide'): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $multi = curl_multi_init();
        $handles = [];

        foreach ($requests as $index => $request) {
            $ch = curl_init($request['url'] ?? $baseUrl.($request['path'] ?? $defaultPath));
            if ($ch === false) {
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($request['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
                CURLOPT_TIMEOUT => $timeoutSeconds,
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$index] = $ch;
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 0.05);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $results = [];
        foreach ($handles as $index => $ch) {
            $raw = (string) curl_multi_getcontent($ch);
            $results[] = [
                'index' => $index,
                'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'body' => json_decode($raw, true),
                'raw' => $raw,
                'latency_ms' => (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
                'error' => curl_error($ch),
            ];
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }

        curl_multi_close($multi);

        return $results;
    }
}
