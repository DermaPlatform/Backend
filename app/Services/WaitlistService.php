<?php

namespace App\Services;

use App\Enums\NotificationKind;
use App\Exceptions\BookingNotAllowedException;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Notifications\ClinicUpdate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Patients waiting for a slot to open on a full day.
 *
 * Nobody has to watch the calendar for them: every path that frees a slot
 * (a cancellation, a lapsed hold, a moved appointment) calls slotFreed(),
 * and everyone waiting on that doctor and day hears about it at once. The
 * first of them to book gets it, through the normal booking path.
 */
class WaitlistService
{
    /**
     * Put the patient on the list for this doctor's day, or refresh the
     * entry they already have for it.
     *
     * @throws BookingNotAllowedException
     */
    public function join(User $patient, User $doctor, Service $service, string $date): WaitlistEntry
    {
        if (! $doctor->isBookableDoctor()) {
            throw new BookingNotAllowedException('This doctor is not accepting patients right now.');
        }

        $offersService = $doctor->offeredServices()
            ->wherePivot('service_id', $service->id)
            ->wherePivot('is_active', true)
            ->exists();

        if (! $offersService) {
            throw new BookingNotAllowedException('This doctor does not offer that service.', 'service_id');
        }

        $existing = WaitlistEntry::query()
            ->where('patient_id', $patient->id)
            ->where('doctor_id', $doctor->id)
            ->whereDate('date', $date)
            ->first();

        if ($existing === null) {
            $this->assertRoomForAnother($patient);

            return WaitlistEntry::create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'service_id' => $service->id,
                'date' => $date,
            ]);
        }

        $existing->update(['service_id' => $service->id, 'notified_at' => null]);

        return $existing->refresh();
    }

    /**
     * Tell everyone waiting on this doctor's day that a slot just opened.
     *
     * A slot in the past is of no use to anyone, and the patient who gave the
     * slot up is not told about their own cancellation. Each entry is told
     * once and then retired, so a busy day does not keep pinging the same
     * people; a patient who missed out can join again.
     *
     * @return int how many patients were told
     */
    public function slotFreed(int $doctorId, CarbonInterface $startAt, ?int $exceptPatientId = null): int
    {
        $start = CarbonImmutable::instance($startAt);

        if ($start->isPast()) {
            return 0;
        }

        $date = $start->timezone(config('beauty.clinic_timezone'))->toDateString();

        $entries = WaitlistEntry::query()
            ->with('patient')
            ->where('doctor_id', $doctorId)
            ->whereDate('date', $date)
            ->whereNull('notified_at')
            ->when($exceptPatientId !== null, fn ($query) => $query->where('patient_id', '!=', $exceptPatientId))
            ->get();

        foreach ($entries as $entry) {
            $entry->update(['notified_at' => now()]);

            $entry->patient->notify(new ClinicUpdate(NotificationKind::WaitlistSlotAvailable, [
                'waitlist_entry_id' => $entry->id,
                'doctor_id' => $doctorId,
                'service_id' => $entry->service_id,
                'date' => $date,
                'start_at' => $start->timezone(config('beauty.clinic_timezone'))->toIso8601String(),
            ]));
        }

        return $entries->count();
    }

    /**
     * @throws BookingNotAllowedException
     */
    private function assertRoomForAnother(User $patient): void
    {
        $limit = (int) config('beauty.waitlist.max_entries_per_patient');

        $waiting = WaitlistEntry::query()
            ->where('patient_id', $patient->id)
            ->waiting()
            ->count();

        if ($waiting >= $limit) {
            throw new BookingNotAllowedException(
                "You can wait on at most {$limit} days at once. Leave one of them first.",
                'date',
            );
        }
    }
}
