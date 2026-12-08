<?php

use App\Enums\AppointmentStatus;
use App\Enums\AuditAction;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Visits close themselves once their day is over; the doctor only marks the
 * patients who did not come, prompted by the evening summary.
 */
beforeEach(function (): void {
    $this->timezone = config('beauty.clinic_timezone');
    $this->travelTo(CarbonImmutable::parse('2026-09-20 18:00', $this->timezone));

    $this->doctor = User::factory()->doctor()->create();
    $this->service = Service::factory()->create();
});

function visitAt(string $start, AppointmentStatus $status = AppointmentStatus::Approved, int $minutes = 30): Appointment
{
    $startAt = CarbonImmutable::parse($start, test()->timezone);

    return Appointment::factory()->approved()->create([
        'doctor_id' => test()->doctor->id,
        'service_id' => test()->service->id,
        'start_at' => $startAt,
        'end_at' => $startAt->addMinutes($minutes),
        'status' => $status,
        'price' => 100,
    ]);
}

it('completes confirmed visits once their clinic day is over', function (): void {
    $yesterday = visitAt('2026-09-19 10:00');
    $lateYesterday = visitAt('2026-09-19 23:30');
    $earlierToday = visitAt('2026-09-20 10:00');
    $upcoming = visitAt('2026-09-21 10:00');

    $this->artisan('appointments:complete-finished')->assertSuccessful();

    expect($yesterday->refresh()->status)->toBe(AppointmentStatus::Completed)
        ->and($lateYesterday->refresh()->status)->toBe(AppointmentStatus::Completed)
        ->and($earlierToday->refresh()->status)->toBe(AppointmentStatus::Approved)
        ->and($upcoming->refresh()->status)->toBe(AppointmentStatus::Approved);
});

it('leaves visits that were never confirmed alone', function (): void {
    $cancelled = visitAt('2026-09-20 09:00', AppointmentStatus::Cancelled);
    $awaiting = visitAt('2026-09-20 09:30', AppointmentStatus::AwaitingReview);

    $this->artisan('appointments:complete-finished')->assertSuccessful();

    expect($cancelled->refresh()->status)->toBe(AppointmentStatus::Cancelled)
        ->and($awaiting->refresh()->status)->toBe(AppointmentStatus::AwaitingReview);
});

it('counts automatically completed visits in the doctor income', function (): void {
    visitAt('2026-09-19 10:00');

    $this->artisan('appointments:complete-finished');

    $this->actingAsPortal($this->doctor)
        ->getJson(route('api.v1.doctor.income', ['from' => '2026-09-01', 'to' => '2026-09-30']))
        ->assertOk()
        ->assertJsonPath('data.appointments.count', 1);
});

it('lets the doctor mark a past confirmed visit as a no-show', function (): void {
    $visit = visitAt('2026-09-20 10:00');

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.no-show', $visit))
        ->assertOk()
        ->assertJsonPath('data.status', AppointmentStatus::NoShow->value);

    expect(AuditLog::where('action', AuditAction::AppointmentMarkedNoShow)->count())->toBe(1);
});

it('takes a visit completed automatically back out of the income', function (): void {
    $visit = visitAt('2026-09-19 10:00');
    $this->artisan('appointments:complete-finished');

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.no-show', $visit))
        ->assertOk();

    $this->getJson(route('api.v1.doctor.income', ['from' => '2026-09-01', 'to' => '2026-09-30']))
        ->assertJsonPath('data.appointments.count', 0);
});

it('refuses a no-show for a visit that has not started', function (): void {
    $visit = visitAt('2026-09-21 10:00');

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.no-show', $visit))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('start_at');
});

it('refuses a no-show once the window has passed', function (): void {
    $visit = visitAt('2026-09-01 10:00', AppointmentStatus::Completed);

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.no-show', $visit))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('start_at');
});

it('refuses a no-show for a visit that was cancelled', function (): void {
    $visit = visitAt('2026-09-20 10:00', AppointmentStatus::Cancelled);

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.no-show', $visit))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

it('keeps another clinic out of the no-show', function (): void {
    $visit = visitAt('2026-09-20 10:00');
    $otherDoctor = User::factory()->doctor()->create();

    $this->actingAsPortal($otherDoctor)
        ->postJson(route('api.v1.staff.appointments.no-show', $visit))
        ->assertForbidden();

    expect($visit->refresh()->status)->toBe(AppointmentStatus::Approved);
});

it('treats a no-show as closed for cancellation', function (): void {
    $visit = visitAt('2026-09-20 10:00', AppointmentStatus::NoShow);

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.cancel', $visit), ['reason' => 'x'])
        ->assertUnprocessable();
});

it('sends each doctor the day they still have to check, once', function (): void {
    visitAt('2026-09-20 10:00');
    visitAt('2026-09-20 11:00');
    visitAt('2026-09-20 12:00', AppointmentStatus::NoShow);
    visitAt('2026-09-19 10:00');
    visitAt('2026-09-21 10:00');

    $this->artisan('appointments:send-daily-summaries')->assertSuccessful();

    $notice = $this->doctor->notifications()->sole();

    expect($notice->data)->toBe([
        'kind' => 'appointments.daily_summary',
        'date' => '2026-09-20',
        'visits' => 2,
        'no_shows' => 1,
    ]);
});

it('sends no summary to a doctor with nothing left to check', function (): void {
    visitAt('2026-09-20 10:00', AppointmentStatus::NoShow);
    visitAt('2026-09-20 11:00', AppointmentStatus::Cancelled);

    $idle = User::factory()->doctor()->create(['is_active' => false]);
    Appointment::factory()->approved()->create([
        'doctor_id' => $idle->id,
        'start_at' => CarbonImmutable::parse('2026-09-20 10:00', $this->timezone),
        'end_at' => CarbonImmutable::parse('2026-09-20 10:30', $this->timezone),
    ]);

    $this->artisan('appointments:send-daily-summaries')->assertSuccessful();

    expect($this->doctor->notifications()->count())->toBe(0)
        ->and($idle->notifications()->count())->toBe(0);
});
