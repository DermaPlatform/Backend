<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\JoinWaitlistRequest;
use App\Http\Resources\Api\V1\WaitlistEntryResource;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Services\WaitlistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A patient's own waitlist: the full days they asked to hear about.
 */
class WaitlistController extends Controller
{
    /**
     * Days still being waited on, soonest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $entries = WaitlistEntry::query()
            ->with(['doctor.doctorProfile', 'service'])
            ->where('patient_id', $request->user()->id)
            ->waiting()
            ->orderBy('date')
            ->get();

        return WaitlistEntryResource::collection($entries);
    }

    public function store(JoinWaitlistRequest $request, WaitlistService $waitlist): JsonResponse
    {
        $entry = $waitlist->join(
            $request->user(),
            User::findOrFail($request->integer('doctor_id')),
            Service::findOrFail($request->integer('service_id')),
            $request->string('date')->value(),
        );

        return response()->json([
            'message' => 'You will be notified when a slot opens on that day.',
            'data' => new WaitlistEntryResource($entry->load(['doctor', 'service'])),
        ], 201);
    }

    /**
     * Leave the list.
     *
     * The id is looked up among the caller's own entries rather than bound
     * to the route, so another patient's entry reads as missing and the role
     * check runs before anything is loaded.
     */
    public function destroy(Request $request, int $entry): JsonResponse
    {
        WaitlistEntry::query()
            ->where('patient_id', $request->user()->id)
            ->findOrFail($entry)
            ->delete();

        return response()->json(['message' => 'Removed from the waitlist.']);
    }
}
