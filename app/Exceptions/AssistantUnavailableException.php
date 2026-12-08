<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The assistant could not produce an answer: the AI service is down, out of
 * free quota, or declined. Retrying later may work, hence a 503.
 */
class AssistantUnavailableException extends Exception
{
    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 503);
    }
}
