<?php

namespace App\Console\Commands;

use App\Enums\NotificationKind;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\DoctorProfile;
use App\Notifications\ClinicUpdate;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Warns doctors whose subscription is about to run out.
 *
 * Once per end date: the time of the last reminder is kept on the profile,
 * and approving a renewal clears it, so the next end date gets its own. A
 * doctor who already sent a renewal receipt is not nagged while it waits.
 */
class SendSubscriptionReminders extends Command
{
    protected $signature = 'subscriptions:send-reminders';

    protected $description = 'Remind doctors whose subscription ends soon to renew it';

    public function handle(): int
    {
        $days = (int) config('beauty.subscriptions.reminder_days');
        $timezone = config('beauty.clinic_timezone');
        $sent = 0;

        DoctorProfile::query()
            ->with('user')
            ->where('subscription_status', '!=', SubscriptionStatus::Expired)
            ->whereNotNull('subscription_ends_at')
            ->where('subscription_ends_at', '>', now())
            ->where('subscription_ends_at', '<=', now()->addDays($days))
            ->whereNull('renewal_reminded_at')
            ->whereHas('user', fn (Builder $user) => $user
                ->where('is_active', true)
                ->whereDoesntHave('subscriptionRenewals', fn (Builder $renewal) => $renewal
                    ->where('status', PaymentStatus::Submitted)))
            ->each(function (DoctorProfile $profile) use ($timezone, &$sent): void {
                $profile->user->notify(new ClinicUpdate(NotificationKind::SubscriptionExpiring, [
                    'ends_at' => $profile->subscription_ends_at->timezone($timezone)->toIso8601String(),
                    'days_left' => (int) ceil(now()->diffInDays($profile->subscription_ends_at)),
                ]));

                $profile->update(['renewal_reminded_at' => now()]);

                $sent++;
            });

        $this->info("Sent {$sent} subscription reminder(s).");

        return self::SUCCESS;
    }
}
