<?php

use App\Enums\AppointmentStatus;
use App\Enums\NotificationKind;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\DoctorSchedule;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Notifications\ClinicUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/**
 * The patient moves their own appointment instead of cancelling, paying
 * again and booking again.
 */
beforeEach(function (): void {
    $this->timezone = config('beauty.clinic_timezone');
    $this->travelTo(CarbonImmutable::parse('2026-09-14 08:00', $this->timezone));

    $this->patient = User::factory()->patient()->create();
    $this->doctor = User::factory()->doctor()->create();
    $this->secretary = User::factory()->secretary($this->doctor)->create();
    $this->service = Service::factory()->create();

    $this->doctor->offeredServices()->attach($this->service->id, [
        'price' => 150,
        'duration_minutes' => 30,
        'is_active' => true,
    ]);

    $this->originalStart = CarbonImmutable::parse('2026-09-20 10:00', $this->timezone);
    $this->newStart = CarbonImmutable::parse('2026-09-20 14:00', $this->timezone);

    DoctorSchedule::factory()->create([
        'doctor_id' => $this->doctor->id,
        'weekday' => $this->originalStart->dayOfWeek,
        'starts_at' => '09:00:00',
        'ends_at' => '17:00:00',
        'slot_minutes' => 30,
    ]);

    $this->appointment = Appointment::factory()->approved()->create([
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'service_id' => $this->service->id,
        'start_at' => $this->originalStart,
        'end_at' => $this->originalStart->addMinutes(45),
        'price' => 150,
        'reminded_day_before_at' => now(),
    ]);

    $this->payment = Payment::factory()->create([
        'appointment_id' => $this->appointment->id,
        'patient_id' => $this->patient->id,
        'status' => PaymentStatus::Verified,
    ]);
});

function moveTo(CarbonImmutable $start): TestResponse
{
    return test()->actingAsPortal(test()->patient)
        ->postJson(route('api.v1.appointments.reschedule', test()->appointment), [
            'start_at' => $start->toIso8601String(),
        ]);
}

it('moves the appointment and keeps its payment, price and length', function (): void {
    moveTo($this->newStart)
        ->assertOk()
        ->assertJsonPath('data.status', AppointmentStatus::Approved->value);

    $moved = $this->appointment->refresh();

    expect($moved->start_at->eq($this->newStart))->toBeTrue()
        ->and($moved->start_at->diffInMinutes($moved->end_at))->toBe(45.0)
        ->and($moved->price)->toBe('150.00')
        ->and($moved->reschedule_count)->toBe(1)
        ->and($moved->reminded_day_before_at)->toBeNull()
        ->and($this->payment->refresh()->appointment_id)->toBe($moved->id);
});

it('tells the doctor and the secretary about the move', function (): void {
    Notification::fake();

    moveTo($this->newStart)->assertOk();

    foreach ([$this->doctor, $this->secretary] as $staff) {
        Notification::assertSentTo(
            $staff,
            ClinicUpdate::class,
            fn (ClinicUpdate $notice) => $notice->toArray($staff)['kind'] === NotificationKind::AppointmentRescheduled->value,
        );
    }
});

it('frees the old time for patients waiting on that day', function (): void {
    Notification::fake();
    $waiting = User::factory()->patient()->create();
    WaitlistEntry::factory()->create([
        'patient_id' => $waiting->id,
        'doctor_id' => $this->doctor->id,
        'service_id' => $this->service->id,
        'date' => '2026-09-20',
    ]);

    moveTo($this->newStart)->assertOk();

    Notification::assertSentTo($waiting, ClinicUpdate::class);
});

it('refuses a time that is already taken', function (): void {
    Appointment::factory()->approved()->create([
        'doctor_id' => $this->doctor->id,
        'start_at' => $this->newStart,
        'end_at' => $this->newStart->addMinutes(30),
    ]);

    moveTo($this->newStart)->assertConflict();

    expect($this->appointment->refresh()->start_at->eq($this->originalStart))->toBeTrue();
});

it('refuses a time outside the doctor\'s hours', function (): void {
    moveTo(CarbonImmutable::parse('2026-09-20 20:00', $this->timezone))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('start_at');
});

it('does not count the appointment\'s own slot as a clash', function (): void {
    moveTo($this->originalStart->addMinutes(30))->assertOk();
});

it('refuses a move inside the notice period', function (): void {
    $this->travelTo($this->originalStart->subHours(10));

    moveTo($this->newStart)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('start_at');
});

it('caps how many times one appointment may be moved', function (): void {
    config(['beauty.max_reschedules_per_appointment' => 1]);

    moveTo($this->newStart)->assertOk();
    moveTo($this->newStart->addHour())
        ->assertUnprocessable()
        ->assertJsonValidationErrors('start_at');
});

it('refuses to move a closed appointment', function (): void {
    $this->appointment->update(['status' => AppointmentStatus::Cancelled]);

    moveTo($this->newStart)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

it('lets only the patient who booked move it', function (): void {
    $this->actingAsPortal(User::factory()->patient()->create())
        ->postJson(route('api.v1.appointments.reschedule', $this->appointment), [
            'start_at' => $this->newStart->toIso8601String(),
        ])
        ->assertForbidden();
});
