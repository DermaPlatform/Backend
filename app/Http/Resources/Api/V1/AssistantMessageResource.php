<?php

namespace App\Http\Resources\Api\V1;

use App\Models\AssistantMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AssistantMessage
 */
class AssistantMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'actions' => $this->actions ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
