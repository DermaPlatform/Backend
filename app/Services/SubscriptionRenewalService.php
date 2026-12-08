<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\NotificationKind;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Exceptions\BookingNotAllowedException;
use App\Models\AuditLog;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Notifications\ClinicUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Doctors renewing their own subscription.
 *
 * The admin used to collect the money elsewhere and then type a new end date
 * by hand. Now the doctor uploads the transfer receipt and says how many
 * months it pays for, and the admin's only job is to look and approve: the
 * new end date is worked out here.
 */
class SubscriptionRenewalService
{
    /**
     * File the receipt and put it in front of the admins.
     *
     * @throws BookingNotAllowedException when a renewal is already waiting for review
     */
    public function submit(
        User $doctor,
        UploadedFile $receipt,
        int $months,
        ?string $method,
        ?string $reference,
    ): SubscriptionRenewal {
        $renewal = DB::transaction(function () use ($doctor, $receipt, $months, $method, $reference): SubscriptionRenewal {
            $pending = SubscriptionRenewal::query()
                ->where('doctor_id', $doctor->id)
                ->where('status', PaymentStatus::Submitted)
                ->lockForUpdate()
                ->exists();

            if ($pending) {
                throw new BookingNotAllowedException(
                    'A renewal receipt is already waiting for review.',
                    'receipt',
                );
            }

            return SubscriptionRenewal::create([
                'doctor_id' => $doctor->id,
                'months' => $months,
                'receipt_path' => $receipt->store(
                    config('beauty.subscriptions.renewal_directory'),
                    config('beauty.uploads.private_disk'),
                ),
                'method' => $method,
                'reference' => $reference,
                'status' => PaymentStatus::Submitted,
            ]);
        });

        $notice = new ClinicUpdate(NotificationKind::SubscriptionRenewalSubmitted, [
            'renewal_id' => $renewal->id,
            'doctor_id' => $doctor->id,
            'months' => $months,
        ]);

        User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->get()
            ->each(fn (User $admin) => $admin->notify($notice));

        return $renewal;
    }

    /**
     * Accept the receipt and move the end date on by the months paid for.
     *
     * Months are added to whichever is later, today or the current end date,
     * so paying early never loses days and a doctor who already lapsed starts
     * again from today rather than from a date in the past.
     *
     * @throws BookingNotAllowedException when the renewal was already decided
     */
    public function approve(SubscriptionRenewal $renewal, User $admin): SubscriptionRenewal
    {
        return DB::transaction(function () use ($renewal, $admin): SubscriptionRenewal {
            $renewal = SubscriptionRenewal::query()->lockForUpdate()->findOrFail($renewal->id);
            $this->assertUndecided($renewal);

            $profile = $renewal->doctor->doctorProfile()->lockForUpdate()->firstOrFail();
            $timezone = config('beauty.clinic_timezone');

            $currentEnd = $profile->subscription_ends_at === null
                ? null
                : CarbonImmutable::instance($profile->subscription_ends_at)->timezone($timezone);

            $from = $currentEnd !== null && $currentEnd->isFuture()
                ? $currentEnd
                : CarbonImmutable::now($timezone);

            $newEnd = $from->addMonthsNoOverflow($renewal->months)->endOfDay()->utc();

            $before = [
                'status' => $profile->subscription_status->value,
                'ends_at' => $profile->subscription_ends_at?->toIso8601String(),
            ];

            $profile->update([
                'subscription_status' => SubscriptionStatus::Active,
                'subscription_ends_at' => $newEnd,
                'renewal_reminded_at' => null,
            ]);

            $renewal->update([
                'status' => PaymentStatus::Verified,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
                'extended_to' => $newEnd,
            ]);

            AuditLog::record($admin, AuditAction::SubscriptionRenewalApproved, $renewal->doctor, [
                'renewal_id' => $renewal->id,
                'months' => $renewal->months,
                'from' => $before,
                'to' => ['status' => SubscriptionStatus::Active->value, 'ends_at' => $newEnd->toIso8601String()],
            ]);

            $renewal->doctor->notify(new ClinicUpdate(NotificationKind::SubscriptionRenewalApproved, [
                'renewal_id' => $renewal->id,
                'ends_at' => $newEnd->timezone($timezone)->toIso8601String(),
            ]));

            return $renewal->refresh();
        });
    }

    /**
     * Turn the receipt down. The subscription is left exactly as it was, and
     * the doctor may send another.
     *
     * @throws BookingNotAllowedException when the renewal was already decided
     */
    public function reject(SubscriptionRenewal $renewal, User $admin, string $reason): SubscriptionRenewal
    {
        return DB::transaction(function () use ($renewal, $admin, $reason): SubscriptionRenewal {
            $renewal = SubscriptionRenewal::query()->lockForUpdate()->findOrFail($renewal->id);
            $this->assertUndecided($renewal);

            $renewal->update([
                'status' => PaymentStatus::Rejected,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
            ]);

            AuditLog::record($admin, AuditAction::SubscriptionRenewalRejected, $renewal->doctor, [
                'renewal_id' => $renewal->id,
                'reason' => $reason,
            ]);

            $renewal->doctor->notify(new ClinicUpdate(NotificationKind::SubscriptionRenewalRejected, [
                'renewal_id' => $renewal->id,
                'reason' => $reason,
            ]));

            return $renewal->refresh();
        });
    }

    /**
     * @throws BookingNotAllowedException
     */
    private function assertUndecided(SubscriptionRenewal $renewal): void
    {
        if ($renewal->status !== PaymentStatus::Submitted) {
            throw new BookingNotAllowedException('This renewal has already been reviewed.', 'status');
        }
    }
}
