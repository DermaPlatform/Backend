<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Enums\NotificationKind;
use App\Models\Appointment;
use App\Notifications\ClinicUpdate;
use Illuminate\Console\Command;

/**
 * Reminds patients of confirmed visits: the day before, and shortly before.
 *
 * Each reminder goes out once, recorded on the appointment. A visit booked
 * inside the short window gets only the short reminder, never a "tomorrow"
 * notice for something an hour away. Moving the appointment clears both, so
 * the patient is reminded of the new time.
 */
class SendAppointmentReminders extends Command
{
    protected $signature = 'appointments:send-reminders';

    protected $description = 'Remind patients of their upcoming confirmed appointments';

    public function handle(): int
    {
        $dayBeforeHours = (int) config('beauty.automation.reminder_hours.day_before');
        $soonHours = (int) config('beauty.automation.reminder_hours.soon');
        $timezone = config('beauty.clinic_timezone');

        $sent = 0;

        Appointment::query()
            ->with('patient')
            ->where('status', AppointmentStatus::Approved)
            ->where('start_at', '>', now())
            ->where('start_at', '<=', now()->addHours($dayBeforeHours))
            ->where(fn ($query) => $query->whereNull('reminded_day_before_at')->orWhereNull('reminded_soon_at'))
            ->chunkById(200, function ($appointments) use ($soonHours, $timezone, &$sent): void {
                foreach ($appointments as $appointment) {
                    $isSoon = $appointment->start_at->lessThanOrEqualTo(now()->addHours($soonHours));

                    if ($isSoon && $appointment->reminded_soon_at !== null) {
                        continue;
                    }

                    if (! $isSoon && $appointment->reminded_day_before_at !== null) {
                        continue;
                    }

                    $appointment->patient->notify(new ClinicUpdate(NotificationKind::AppointmentReminder, [
                        'appointment_id' => $appointment->id,
                        'start_at' => $appointment->start_at->timezone($timezone)->toIso8601String(),
                        'when' => $isSoon ? 'soon' : 'day_before',
                    ]));

                    $appointment->update($isSoon
                        ? [
                            'reminded_soon_at' => now(),
                            'reminded_day_before_at' => $appointment->reminded_day_before_at ?? now(),
                        ]
                        : ['reminded_day_before_at' => now()]);

                    $sent++;
                }
            });

        $this->info("Sent {$sent} appointment reminder(s).");

        return self::SUCCESS;
    }
}
