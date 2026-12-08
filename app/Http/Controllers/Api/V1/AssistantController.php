<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SendAssistantMessageRequest;
use App\Http\Resources\Api\V1\AssistantMessageResource;
use App\Services\Assistant\AssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The patient's chat with the assistant.
 */
class AssistantController extends Controller
{
    private const SHOWN_MESSAGES = 50;

    public function __construct(private readonly AssistantService $assistant) {}

    /**
     * The running conversation, oldest message first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $messages = $this->assistant->conversationFor($request->user())
            ->messages()
            ->latest('id')
            ->limit(self::SHOWN_MESSAGES)
            ->get()
            ->reverse()
            ->values();

        return AssistantMessageResource::collection($messages);
    }

    public function store(SendAssistantMessageRequest $request): JsonResponse
    {
        $reply = $this->assistant->reply($request->user(), $request->string('message')->value());

        return response()->json(['data' => new AssistantMessageResource($reply)], 201);
    }

    /**
     * Clear the chat: the next question starts a fresh conversation.
     */
    public function reset(Request $request): JsonResponse
    {
        $this->assistant->startOver($request->user());

        return response()->json(['message' => 'Started a new conversation.']);
    }
}
