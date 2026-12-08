<?php

use App\Enums\AppointmentStatus;
use App\Enums\NotificationKind;
use App\Enums\SubscriptionStatus;
use App\Models\Appointment;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Notifications\ClinicUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/**
 * Patients are reminded of their visits, and doctors of their subscription,
 * without anyone at the clinic having to remember to do it.
 */
beforeEach(function (): void {
    $this->timezone = config('beauty.clinic_timezone');
    $this->travelTo(CarbonImmutable::parse('2026-09-20 10:00', $this->timezone));

    Notification::fake();
});

function confirmedVisitIn(int $minutesFromNow, AppointmentStatus $status = AppointmentStatus::Approved): Appointment
{
    $start = now()->addMinutes($minutesFromNow);

    return Appointment::factory()->approved()->create([
        'start_at' => $start,
        'end_at' => $start->copy()->addMinutes(30),
        'status' => $status,
    ]);
}

function remindersSentTo(User $patient, string $when): int
{
    return Notification::sent($patient, ClinicUpdate::class)
        ->filter(fn (ClinicUpdate $notice) => $notice->toArray($patient)['kind'] === NotificationKind::AppointmentReminder->value
            && $notice->toArray($patient)['when'] === $when)
        ->count();
}

it('reminds the patient the day before a confirmed visit', function (): void {
    $visit = confirmedVisitIn(20 * 60);

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    expect(remindersSentTo($visit->patient, 'day_before'))->toBe(1)
        ->and(remindersSentTo($visit->patient, 'soon'))->toBe(0)
        ->and($visit->refresh()->reminded_day_before_at)->not->toBeNull();
});

it('reminds again shortly before the visit, once each', function (): void {
    $visit = confirmedVisitIn(20 * 60);

    $this->artisan('appointments:send-reminders');
    $this->artisan('appointments:send-reminders');

    $this->travel(19)->hours();

    $this->artisan('appointments:send-reminders');
    $this->artisan('appointments:send-reminders');

    expect(remindersSentTo($visit->patient, 'day_before'))->toBe(1)
        ->and(remindersSentTo($visit->patient, 'soon'))->toBe(1);
});

it('sends only the short reminder for a visit booked at the last minute', function (): void {
    $visit = confirmedVisitIn(90);

    $this->artisan('appointments:send-reminders');

    expect(remindersSentTo($visit->patient, 'soon'))->toBe(1)
        ->and(remindersSentTo($visit->patient, 'day_before'))->toBe(0)
        ->and($visit->refresh()->reminded_day_before_at)->not->toBeNull();
});

it('does not remind for visits that are not confirmed or are too far away', function (): void {
    $unpaid = confirmedVisitIn(5 * 60, AppointmentStatus::PendingPayment);
    $cancelled = confirmedVisitIn(5 * 60, AppointmentStatus::Cancelled);
    $nextWeek = confirmedVisitIn(7 * 24 * 60);

    $this->artisan('appointments:send-reminders');

    Notification::assertNothingSentTo([$unpaid->patient, $cancelled->patient, $nextWeek->patient]);
});

function doctorWhoseSubscriptionEndsIn(int $days): User
{
    $doctor = User::factory()->doctor()->create();
    $doctor->doctorProfile->update([
        'subscription_status' => SubscriptionStatus::Active,
        'subscription_ends_at' => now()->addDays($days),
    ]);

    return $doctor;
}

it('warns a doctor whose subscription ends within the reminder window, once', function (): void {
    $doctor = doctorWhoseSubscriptionEndsIn(5);

    $this->artisan('subscriptions:send-reminders')->assertSuccessful();
    $this->artisan('subscriptions:send-reminders');

    Notification::assertSentToTimes($doctor, ClinicUpdate::class, 1);
    expect($doctor->doctorProfile->refresh()->renewal_reminded_at)->not->toBeNull();
});

it('does not warn a doctor with time to spare or a renewal already sent', function (): void {
    $plenty = doctorWhoseSubscriptionEndsIn(40);
    $alreadyRenewing = doctorWhoseSubscriptionEndsIn(3);
    SubscriptionRenewal::factory()->create(['doctor_id' => $alreadyRenewing->id]);

    $this->artisan('subscriptions:send-reminders');

    Notification::assertNothingSentTo([$plenty, $alreadyRenewing]);
});

it('warns again for the next end date after the admin extends', function (): void {
    $doctor = doctorWhoseSubscriptionEndsIn(5);
    $admin = User::factory()->admin()->create();

    $this->artisan('subscriptions:send-reminders');

    $this->actingAsPortal($admin)
        ->postJson(route('api.v1.admin.doctors.extend-subscription', $doctor), [
            'ends_at' => now($this->timezone)->addDays(40)->toDateString(),
        ])
        ->assertOk();

    $this->travel(36)->days();
    $this->artisan('subscriptions:send-reminders');

    Notification::assertSentToTimes($doctor, ClinicUpdate::class, 2);
});
