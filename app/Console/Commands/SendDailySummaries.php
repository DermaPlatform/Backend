<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Enums\NotificationKind;
use App\Models\Appointment;
use App\Models\User;
use App\Notifications\ClinicUpdate;
use Illuminate\Console\Command;

/**
 * Sends each doctor the day's confirmed visits in the evening.
 *
 * With no secretary at the desk, nobody else knows who actually came. Visits
 * left confirmed are completed on their own once the day is over, so this is
 * the doctor's prompt to mark the patients who did not come before that.
 */
class SendDailySummaries extends Command
{
    protected $signature = 'appointments:send-daily-summaries';

    protected $description = "Send each doctor today's visits to mark the no-shows";

    public function handle(): int
    {
        $timezone = config('beauty.clinic_timezone');
        $today = now($timezone)->startOfDay();
        $sent = 0;

        $counts = Appointment::query()
            ->whereIn('status', [AppointmentStatus::Approved, AppointmentStatus::NoShow])
            ->where('start_at', '>=', $today->copy()->utc())
            ->where('start_at', '<', $today->copy()->addDay()->utc())
            ->selectRaw('doctor_id, status, count(*) as total')
            ->groupBy('doctor_id', 'status')
            ->get()
            ->groupBy('doctor_id');

        User::query()
            ->whereIn('id', $counts->keys())
            ->where('is_active', true)
            ->each(function (User $doctor) use ($counts, $today, &$sent): void {
                $byStatus = $counts[$doctor->id]->mapWithKeys(
                    fn (Appointment $row): array => [$row->status->value => $row->total],
                );
                $pending = (int) ($byStatus[AppointmentStatus::Approved->value] ?? 0);

                if ($pending === 0) {
                    return;
                }

                $doctor->notify(new ClinicUpdate(NotificationKind::DailySummary, [
                    'date' => $today->toDateString(),
                    'visits' => $pending,
                    'no_shows' => (int) ($byStatus[AppointmentStatus::NoShow->value] ?? 0),
                ]));

                $sent++;
            });

        $this->info("Sent {$sent} daily summar(ies).");

        return self::SUCCESS;
    }
}
