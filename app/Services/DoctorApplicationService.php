<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\AuditAction;
use App\Enums\NotificationKind;
use App\Enums\UserRole;
use App\Exceptions\BookingNotAllowedException;
use App\Models\AuditLog;
use App\Models\DoctorApplication;
use App\Models\User;
use App\Notifications\ClinicUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Doctors asking to join instead of waiting to be typed in.
 *
 * The doctor fills in their own details, the admins are told, and approving
 * opens the account with the details exactly as the doctor gave them. The
 * admin never handles a password: the doctor is emailed a link to set one.
 */
class DoctorApplicationService
{
    public function __construct(private readonly DoctorAccountService $accounts) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public function submit(array $details): DoctorApplication
    {
        $application = DoctorApplication::create([
            ...$details,
            'status' => ApplicationStatus::Pending,
        ]);

        $notice = new ClinicUpdate(NotificationKind::DoctorApplicationSubmitted, [
            'application_id' => $application->id,
            'name' => $application->name,
        ]);

        User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->get()
            ->each(fn (User $admin) => $admin->notify($notice));

        return $application;
    }

    /**
     * Open the doctor account and send the doctor a link to choose a password.
     *
     * The account starts on the usual trial, so the doctor can set up hours
     * and prices and take bookings before paying anything.
     *
     * @throws BookingNotAllowedException when the application was already decided, or its email or phone is now taken
     */
    public function approve(DoctorApplication $application, User $admin): DoctorApplication
    {
        $application = DB::transaction(function () use ($application, $admin): DoctorApplication {
            $application = DoctorApplication::query()->lockForUpdate()->findOrFail($application->id);
            $this->assertPending($application);

            if (User::where('email', $application->email)->exists()) {
                throw new BookingNotAllowedException('An account with this email already exists.', 'email');
            }

            if (User::where('phone', $application->phone)->exists()) {
                throw new BookingNotAllowedException('An account with this phone number already exists.', 'phone');
            }

            $doctor = $this->accounts->create($admin, [
                'name' => $application->name,
                'email' => $application->email,
                'phone' => $application->phone,
                'password' => Str::password(32),
            ], $application->specialty);

            $application->update([
                'status' => ApplicationStatus::Approved,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'doctor_id' => $doctor->id,
            ]);

            AuditLog::record($admin, AuditAction::DoctorApplicationApproved, $application, [
                'doctor_id' => $doctor->id,
                'email' => $doctor->email,
            ]);

            return $application;
        });

        Password::sendResetLink(['email' => $application->email]);

        return $application->refresh();
    }

    /**
     * @throws BookingNotAllowedException when the application was already decided
     */
    public function reject(DoctorApplication $application, User $admin, string $reason): DoctorApplication
    {
        return DB::transaction(function () use ($application, $admin, $reason): DoctorApplication {
            $application = DoctorApplication::query()->lockForUpdate()->findOrFail($application->id);
            $this->assertPending($application);

            $application->update([
                'status' => ApplicationStatus::Rejected,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
            ]);

            AuditLog::record($admin, AuditAction::DoctorApplicationRejected, $application, [
                'reason' => $reason,
            ]);

            return $application->refresh();
        });
    }

    /**
     * @throws BookingNotAllowedException
     */
    private function assertPending(DoctorApplication $application): void
    {
        if ($application->status !== ApplicationStatus::Pending) {
            throw new BookingNotAllowedException('This application has already been reviewed.', 'status');
        }
    }
}
