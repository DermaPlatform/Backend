<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RejectWithReasonRequest;
use App\Http\Resources\Api\V1\SubscriptionRenewalResource;
use App\Models\SubscriptionRenewal;
use App\Services\SubscriptionRenewalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * The admin's queue of renewal receipts sent by doctors.
 */
class AdminSubscriptionRenewalController extends Controller
{
    public function __construct(private readonly SubscriptionRenewalService $renewals) {}

    /**
     * Oldest first while waiting, so nobody is left at the back of the queue.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::in([
                PaymentStatus::Submitted->value,
                PaymentStatus::Verified->value,
                PaymentStatus::Rejected->value,
            ])],
        ]);

        $status = $request->string('status')->value() ?: PaymentStatus::Submitted->value;

        $renewals = SubscriptionRenewal::query()
            ->with('doctor.doctorProfile')
            ->where('status', $status)
            ->orderBy('created_at', $status === PaymentStatus::Submitted->value ? 'asc' : 'desc')
            ->paginate($this->perPage($request));

        return SubscriptionRenewalResource::collection($renewals);
    }

    public function approve(Request $request, SubscriptionRenewal $renewal): JsonResponse
    {
        $approved = $this->renewals->approve($renewal, $request->user());

        return response()->json([
            'message' => 'Renewal approved and subscription extended.',
            'data' => new SubscriptionRenewalResource($approved->load('doctor.doctorProfile')),
        ]);
    }

    public function reject(RejectWithReasonRequest $request, SubscriptionRenewal $renewal): JsonResponse
    {
        $rejected = $this->renewals->reject($renewal, $request->user(), $request->string('reason')->value());

        return response()->json([
            'message' => 'Renewal rejected.',
            'data' => new SubscriptionRenewalResource($rejected->load('doctor.doctorProfile')),
        ]);
    }
}
