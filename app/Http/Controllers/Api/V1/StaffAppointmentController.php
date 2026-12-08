<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\AuditAction;
use App\Exceptions\BookingNotAllowedException;
use App\Http\Requests\Api\V1\CancelAppointmentByClinicRequest;
use App\Http\Requests\Api\V1\ChangeAppointmentDurationRequest;
use App\Http\Resources\Api\V1\AppointmentResource;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Services\BookingService;
use App\Services\CancellationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What the clinic does to its own calendar: cancel with a reason (US-013),
 * resize an appointment (US-015) and close a visit. Booking for a caller
 * (US-026) is switched off along with the secretary role.
 *
 * Reading the calendar is not here. GET /appointments already scopes itself
 * to the caller's clinic and takes the day, week and status filters.
 */
class StaffAppointmentController extends StaffController
{
    public function __construct(
        private readonly BookingService $booking,
        private readonly CancellationService $cancellation,
    ) {}

    public function cancel(CancelAppointmentByClinicRequest $request, Appointment $appointment): JsonResponse
    {
        $cancelled = $this->cancellation->cancelByClinic(
            $appointment,
            $request->user(),
            $request->string('reason')->value(),
        );

        return response()->json([
            'message' => $cancelled->refund_required
                ? 'Appointment cancelled. The patient has paid and is owed a refund.'
                : 'Appointment cancelled.',
            'data' => new AppointmentResource($cancelled->load(['patient', 'doctor', 'service', 'payment'])),
        ]);
    }

    public function updateDuration(ChangeAppointmentDurationRequest $request, Appointment $appointment): JsonResponse
    {
        $resized = $this->booking->changeDuration(
            $appointment,
            $request->user(),
            $request->integer('duration_minutes'),
        );

        return response()->json([
            'message' => 'Appointment duration updated.',
            'data' => new AppointmentResource($resized->load(['patient', 'doctor', 'service', 'payment'])),
        ]);
    }

    /**
     * Mark a visit as having taken place.
     *
     * This is what moves an appointment into the doctor's income, so it is
     * refused for a visit that has not started yet and written to the trail.
     *
     * @throws BookingNotAllowedException
     */
    public function complete(Request $request, Appointment $appointment): JsonResponse
    {
        Gate::authorize('manage', $appointment);

        if ($appointment->status !== AppointmentStatus::Approved) {
            throw new BookingNotAllowedException('Only a confirmed appointment can be completed.', 'status');
        }

        if ($appointment->start_at->isFuture()) {
            throw new BookingNotAllowedException('This appointment has not started yet.', 'start_at');
        }

        DB::transaction(function () use ($request, $appointment): void {
            $appointment->update(['status' => AppointmentStatus::Completed]);

            AuditLog::record($request->user(), AuditAction::AppointmentCompleted, $appointment, [
                'price' => $appointment->price,
            ]);
        });

        return response()->json([
            'message' => 'Appointment marked as completed.',
            'data' => new AppointmentResource($appointment->load(['patient', 'doctor', 'service', 'payment'])),
        ]);
    }

    /**
     * Record that the patient never came.
     *
     * Visits close themselves as completed once they are over, so this is
     * the one thing the clinic still has to say. It is allowed on a visit
     * already completed automatically, for a few days after it, and takes
     * the visit back out of the doctor's income.
     *
     * @throws BookingNotAllowedException
     */
    public function noShow(Request $request, Appointment $appointment): JsonResponse
    {
        Gate::authorize('manage', $appointment);

        if (! in_array($appointment->status, [AppointmentStatus::Approved, AppointmentStatus::Completed], true)) {
            throw new BookingNotAllowedException('Only a confirmed or completed appointment can be marked as a no-show.', 'status');
        }

        if ($appointment->start_at->isFuture()) {
            throw new BookingNotAllowedException('This appointment has not started yet.', 'start_at');
        }

        $windowDays = (int) config('beauty.automation.no_show_window_days');

        if ($appointment->start_at->addDays($windowDays)->isPast()) {
            throw new BookingNotAllowedException(
                "A no-show can only be recorded within {$windowDays} days of the appointment.",
                'start_at',
            );
        }

        DB::transaction(function () use ($request, $appointment): void {
            $previous = $appointment->status;

            $appointment->update(['status' => AppointmentStatus::NoShow]);

            AuditLog::record($request->user(), AuditAction::AppointmentMarkedNoShow, $appointment, [
                'from' => $previous->value,
                'price' => $appointment->price,
            ]);
        });

        return response()->json([
            'message' => 'Appointment marked as a no-show.',
            'data' => new AppointmentResource($appointment->load(['patient', 'doctor', 'service', 'payment'])),
        ]);
    }
}
