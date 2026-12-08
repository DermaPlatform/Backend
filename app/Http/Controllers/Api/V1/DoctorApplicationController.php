<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDoctorApplicationRequest;
use App\Services\DoctorApplicationService;
use Illuminate\Http\JsonResponse;

/**
 * The public "join as a doctor" form.
 *
 * Only a confirmation goes back. The application itself is for the admins,
 * and echoing it would only help someone probing which addresses are known.
 */
class DoctorApplicationController extends Controller
{
    public function store(StoreDoctorApplicationRequest $request, DoctorApplicationService $applications): JsonResponse
    {
        $applications->submit($request->validated());

        return response()->json([
            'message' => 'Application received. We will contact you once it has been reviewed.',
        ], 201);
    }
}
