<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ApplicationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RejectWithReasonRequest;
use App\Http\Resources\Api\V1\DoctorApplicationResource;
use App\Models\DoctorApplication;
use App\Services\DoctorApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Doctors' applications as the admin reviews them.
 */
class AdminDoctorApplicationController extends Controller
{
    public function __construct(private readonly DoctorApplicationService $applications) {}

    /**
     * Waiting applications by default, oldest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['sometimes', Rule::enum(ApplicationStatus::class)],
        ]);

        $status = $request->enum('status', ApplicationStatus::class) ?? ApplicationStatus::Pending;

        $applications = DoctorApplication::query()
            ->where('status', $status)
            ->orderBy('created_at', $status === ApplicationStatus::Pending ? 'asc' : 'desc')
            ->paginate($this->perPage($request));

        return DoctorApplicationResource::collection($applications);
    }

    /**
     * Open the doctor account. The doctor gets an email to set a password.
     */
    public function approve(Request $request, DoctorApplication $application): JsonResponse
    {
        $approved = $this->applications->approve($application, $request->user());

        return response()->json([
            'message' => 'Application approved. The doctor has been emailed a link to set a password.',
            'data' => new DoctorApplicationResource($approved),
        ]);
    }

    public function reject(RejectWithReasonRequest $request, DoctorApplication $application): JsonResponse
    {
        $rejected = $this->applications->reject($application, $request->user(), $request->string('reason')->value());

        return response()->json([
            'message' => 'Application rejected.',
            'data' => new DoctorApplicationResource($rejected),
        ]);
    }
}
