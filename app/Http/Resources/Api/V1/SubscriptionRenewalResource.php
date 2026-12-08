<?php

namespace App\Http\Resources\Api\V1;

use App\Models\SubscriptionRenewal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SubscriptionRenewal
 */
class SubscriptionRenewalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status?->value,
            'months' => $this->months,
            'method' => $this->method,
            'reference' => $this->reference,
            'receipt_url' => route('api.v1.subscription-renewals.receipt.show', $this->id),
            'rejection_reason' => $this->rejection_reason,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'extended_to' => $this->extended_to?->timezone(config('beauty.clinic_timezone'))->toIso8601String(),
            'doctor' => new StaffAccountResource($this->whenLoaded('doctor')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
