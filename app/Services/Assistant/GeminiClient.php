<?php

namespace App\Services\Assistant;

use App\Exceptions\AssistantUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The one place that talks to the Gemini API.
 *
 * Speaks Gemini's own content format (role plus parts) so function calls and
 * their responses pass through untouched. Moving to another provider later is
 * a change to this class and to the loop in AssistantService.
 */
class GeminiClient
{
    /**
     * One model turn.
     *
     * @param  array<int, array<string, mixed>>  $contents  Gemini contents, oldest first
     * @param  array<int, array<string, mixed>>  $functions  function declarations the model may call
     * @return array{role: string, parts: array<int, array<string, mixed>>} the model's content, exactly as returned
     *
     * @throws AssistantUnavailableException when the API cannot be reached, refuses, or returns no content
     */
    public function generate(string $systemPrompt, array $contents, array $functions = []): array
    {
        $config = config('beauty.assistant');

        if (blank($config['api_key'])) {
            throw new AssistantUnavailableException('The assistant is not configured.');
        }

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => 0.3,
                'maxOutputTokens' => (int) $config['max_output_tokens'],
            ],
        ];

        if ($functions !== []) {
            $payload['tools'] = [['functionDeclarations' => $functions]];
        }

        /*
         * Retried once on a timeout or a server error: asking the model has no
         * side effects, and the free tier now and then stalls on one request.
         * A 429 is not retried, since waiting a second does not refill quota.
         */
        try {
            $response = Http::baseUrl($config['base_url'])
                ->withHeaders(['x-goog-api-key' => $config['api_key']])
                ->timeout((int) $config['timeout_seconds'])
                ->retry(3, 500, fn (\Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()), throw: false)
                ->acceptJson()
                ->post("/models/{$config['model']}:generateContent", $payload);
        } catch (ConnectionException $exception) {
            Log::warning('Assistant request failed to connect.', ['error' => $exception->getMessage()]);

            throw new AssistantUnavailableException('The assistant could not be reached.');
        }

        if ($response->failed()) {
            Log::warning('Assistant request was refused.', [
                'status' => $response->status(),
                'error' => $response->json('error.message'),
            ]);

            throw new AssistantUnavailableException(
                $response->status() === 429 ? 'The assistant is busy right now.' : 'The assistant could not answer.',
            );
        }

        $parts = $response->json('candidates.0.content.parts');

        if (! is_array($parts) || $parts === []) {
            Log::info('Assistant returned no content.', [
                'finish_reason' => $response->json('candidates.0.finishReason'),
                'block_reason' => $response->json('promptFeedback.blockReason'),
            ]);

            throw new AssistantUnavailableException('The assistant could not answer that.');
        }

        return ['role' => 'model', 'parts' => array_map($this->keepObjectsAsObjects(...), $parts)];
    }

    /**
     * Decoding JSON into PHP arrays turns an empty object into an empty list,
     * so a call with no arguments would go back as "args": [] and Gemini
     * rejects the whole conversation. Restore the object.
     *
     * @param  array<string, mixed>  $part
     * @return array<string, mixed>
     */
    private function keepObjectsAsObjects(array $part): array
    {
        if (isset($part['functionCall']) && ($part['functionCall']['args'] ?? null) === []) {
            $part['functionCall']['args'] = new \stdClass;
        }

        return $part;
    }
}
