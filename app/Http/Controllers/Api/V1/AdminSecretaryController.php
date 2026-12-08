<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateSecretaryRequest;
use App\Http\Resources\Api\V1\StaffAccountResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Secretary accounts as the platform admin manages them (US-025).
 *
 * The secretary role is switched off: no new account can be created and no
 * portal admits one. What is left lets the admin see and deactivate the
 * accounts made before that.
 */
class AdminSecretaryController extends Controller
{
    public function index(User $doctor): AnonymousResourceCollection
    {
        $this->ensureIsDoctor($doctor);

        return StaffAccountResource::collection($doctor->secretaries()->orderBy('name')->get());
    }

    public function update(UpdateSecretaryRequest $request, User $secretary): JsonResponse
    {
        $this->ensureIsSecretary($secretary);

        DB::transaction(function () use ($request, $secretary): void {
            $secretary->update($request->validated());

            if ($request->has('password')) {
                $secretary->revokeAllSessions();

                AuditLog::record($request->user(), AuditAction::AccountPasswordReset, $secretary);
            }
        });

        return response()->json([
            'message' => 'Secretary updated successfully.',
            'data' => new StaffAccountResource($secretary),
        ]);
    }

    /**
     * Deactivate or reactivate the account. Deactivating signs the secretary
     * out everywhere, since they hold the clinic's receipts and calendar.
     */
    public function toggleActive(Request $request, User $secretary): JsonResponse
    {
        $this->ensureIsSecretary($secretary);

        DB::transaction(function () use ($request, $secretary): void {
            $secretary->update(['is_active' => ! $secretary->is_active]);

            if (! $secretary->is_active) {
                $secretary->revokeAllSessions();
            }

            AuditLog::record(
                $request->user(),
                $secretary->is_active ? AuditAction::AccountActivated : AuditAction::AccountDeactivated,
                $secretary,
            );
        });

        return response()->json([
            'message' => $secretary->is_active
                ? 'Secretary activated successfully.'
                : 'Secretary deactivated successfully.',
            'data' => new StaffAccountResource($secretary),
        ]);
    }

    private function ensureIsDoctor(User $user): void
    {
        abort_unless($user->role === UserRole::Doctor, 404);
    }

    private function ensureIsSecretary(User $user): void
    {
        abort_unless($user->role === UserRole::Secretary, 404);
    }
}
