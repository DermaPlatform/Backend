<?php

namespace App\Http\Resources\Api\V1;

use App\Models\DoctorApplication;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DoctorApplication
 */
class DoctorApplicationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status?->value,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'specialty' => $this->specialty,
            'clinic_name' => $this->clinic_name,
            'city' => $this->city,
            'message' => $this->message,
            'rejection_reason' => $this->rejection_reason,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'doctor_id' => $this->doctor_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
