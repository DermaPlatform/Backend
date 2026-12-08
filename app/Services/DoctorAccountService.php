<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Opens a doctor account, whether the admin types it in or approves an
 * application the doctor sent.
 */
class DoctorAccountService
{
    /**
     * Create the account together with its profile. A doctor without a
     * profile row is invisible to the catalog and breaks the subscription
     * check, so the two are written in one transaction.
     *
     * @param  array{name: string, email: string, phone: string, password: string}  $account
     */
    public function create(User $admin, array $account, ?string $specialty): User
    {
        return DB::transaction(function () use ($admin, $account, $specialty): User {
            $doctor = User::create([
                ...$account,
                'role' => UserRole::Doctor,
            ]);

            /*
             * The admin checked this address, either after agreeing terms with
             * the doctor or by approving their application, which is the
             * verification a patient gets by email.
             */
            $doctor->forceFill(['email_verified_at' => now()])->save();

            $doctor->doctorProfile()->create([
                'specialty' => $specialty,
                'subscription_status' => SubscriptionStatus::Trial,
                'subscription_ends_at' => now()->addDays((int) config('beauty.subscriptions.trial_days')),
            ]);

            AuditLog::record($admin, AuditAction::AccountCreated, $doctor, [
                'role' => UserRole::Doctor->value,
                'email' => $doctor->email,
            ]);

            return $doctor;
        });
    }
}
