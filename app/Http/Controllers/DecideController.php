<?php

namespace App\Http\Controllers;

use App\Domain\Sessions\DecideService;
use App\Domain\Validation\EventValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DecideController
{
    public function __construct(private readonly DecideService $service)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->service->handle($request->getContent());
            return response()->json($result['body'], $result['http_status'], [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (EventValidationException $e) {
            return response()->json(['error' => $e->errorCode], 400, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }
}