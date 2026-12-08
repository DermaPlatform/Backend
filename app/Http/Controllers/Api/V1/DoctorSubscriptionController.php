<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSubscriptionRenewalRequest;
use App\Http\Resources\Api\V1\SubscriptionRenewalResource;
use App\Services\SubscriptionRenewalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed in doctor's own subscription, and renewing it.
 */
class DoctorSubscriptionController extends Controller
{
    /**
     * Where the subscription stands and the last few renewals sent.
     */
    public function show(Request $request): JsonResponse
    {
        $doctor = $request->user();
        $profile = $doctor->doctorProfile;

        $renewals = $doctor->subscriptionRenewals()->latest()->limit(10)->get();

        return response()->json([
            'data' => [
                'status' => $profile?->subscriptionStanding()->value,
                'ends_at' => $profile?->subscription_ends_at
                    ?->timezone(config('beauty.clinic_timezone'))->toIso8601String(),
                'grace_ends_at' => $profile?->graceEndsAt()
                    ?->timezone(config('beauty.clinic_timezone'))->toIso8601String(),
                'max_renewal_months' => (int) config('beauty.subscriptions.max_renewal_months'),
                'has_pending_renewal' => $renewals->contains('status', PaymentStatus::Submitted),
                'renewals' => SubscriptionRenewalResource::collection($renewals),
            ],
        ]);
    }

    public function storeRenewal(StoreSubscriptionRenewalRequest $request, SubscriptionRenewalService $renewals): JsonResponse
    {
        $renewal = $renewals->submit(
            $request->user(),
            $request->file('receipt'),
            $request->integer('months'),
            $request->string('method')->value() ?: null,
            $request->string('reference')->value() ?: null,
        );

        return response()->json([
            'message' => 'Renewal receipt sent. The subscription is extended once it is approved.',
            'data' => new SubscriptionRenewalResource($renewal),
        ], 201);
    }
}
