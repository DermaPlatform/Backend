<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Console\Command;

/**
 * Closes confirmed visits once the clinic day they fell on is over.
 *
 * A visit only reaches the doctor's income when it is completed, and waiting
 * for someone to press a button for every patient left the report always
 * behind. The doctor now only acts on the exception: a patient who did not
 * come is marked as a no-show. Waiting for the day to end, rather than for
 * each visit to end, leaves the doctor the evening summary to do that in
 * before anything is closed.
 */
class CompleteFinishedAppointments extends Command
{
    protected $signature = 'appointments:complete-finished';

    protected $description = 'Mark confirmed appointments that have ended as completed';

    public function handle(): int
    {
        $cutoff = now(config('beauty.clinic_timezone'))->startOfDay()->utc();

        $completed = Appointment::query()
            ->where('status', AppointmentStatus::Approved)
            ->where('end_at', '<=', $cutoff)
            ->update(['status' => AppointmentStatus::Completed, 'updated_at' => now()]);

        $this->info("Completed {$completed} finished appointment(s).");

        return self::SUCCESS;
    }
}
