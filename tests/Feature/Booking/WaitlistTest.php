<?php

use App\Enums\AppointmentStatus;
use App\Enums\NotificationKind;
use App\Models\Appointment;
use App\Models\DoctorSchedule;
use App\Models\Service;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Notifications\ClinicUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

/**
 * Patients wait on a full day and hear the moment a slot opens on it,
 * however the slot was freed.
 */
beforeEach(function (): void {
    $this->timezone = config('beauty.clinic_timezone');
    $this->travelTo(CarbonImmutable::parse('2026-09-14 08:00', $this->timezone));

    $this->patient = User::factory()->patient()->create();
    $this->doctor = User::factory()->doctor()->create();
    $this->service = Service::factory()->create();

    $this->doctor->offeredServices()->attach($this->service->id, [
        'price' => 100,
        'duration_minutes' => 30,
        'is_active' => true,
    ]);

    $this->day = '2026-09-20';
    $this->slotStart = CarbonImmutable::parse($this->day.' 10:00', $this->timezone);

    DoctorSchedule::factory()->create([
        'doctor_id' => $this->doctor->id,
        'weekday' => $this->slotStart->dayOfWeek,
        'starts_at' => '09:00:00',
        'ends_at' => '17:00:00',
        'slot_minutes' => 30,
    ]);
});

function waitlistPayload(array $overrides = []): array
{
    return [
        'doctor_id' => test()->doctor->id,
        'service_id' => test()->service->id,
        'date' => test()->day,
        ...$overrides,
    ];
}

function heldSlotOnTheDay(AppointmentStatus $status = AppointmentStatus::Approved): Appointment
{
    return Appointment::factory()->create([
        'doctor_id' => test()->doctor->id,
        'service_id' => test()->service->id,
        'start_at' => test()->slotStart,
        'end_at' => test()->slotStart->addMinutes(30),
        'status' => $status,
        'hold_expires_at' => $status === AppointmentStatus::PendingPayment ? now()->addMinutes(30) : null,
    ]);
}

function waitingPatient(): User
{
    $patient = User::factory()->patient()->create();

    WaitlistEntry::factory()->create([
        'patient_id' => $patient->id,
        'doctor_id' => test()->doctor->id,
        'service_id' => test()->service->id,
        'date' => test()->day,
    ]);

    return $patient;
}

function slotNoticesFor(User $patient): int
{
    return Notification::sent($patient, ClinicUpdate::class)
        ->filter(fn (ClinicUpdate $notice) => $notice->toArray($patient)['kind'] === NotificationKind::WaitlistSlotAvailable->value)
        ->count();
}

it('puts the patient on the list for a day', function (): void {
    $this->actingAsPortal($this->patient)
        ->postJson(route('api.v1.waitlist.store'), waitlistPayload())
        ->assertCreated()
        ->assertJsonPath('data.date', $this->day);

    $this->getJson(route('api.v1.waitlist.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('does not duplicate an entry for the same doctor and day', function (): void {
    $this->actingAsPortal($this->patient);

    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload())->assertCreated();
    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload())->assertCreated();

    expect(WaitlistEntry::count())->toBe(1);
});

it('refuses a day in the past and a service the doctor does not offer', function (): void {
    $this->actingAsPortal($this->patient);

    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload(['date' => '2026-09-01']))
        ->assertJsonValidationErrors('date');

    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload(['service_id' => Service::factory()->create()->id]))
        ->assertJsonValidationErrors('service_id');
});

it('caps how many days a patient waits on at once', function (): void {
    config(['beauty.waitlist.max_entries_per_patient' => 2]);
    $this->actingAsPortal($this->patient);

    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload(['date' => '2026-09-20']))->assertCreated();
    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload(['date' => '2026-09-21']))->assertCreated();
    $this->postJson(route('api.v1.waitlist.store'), waitlistPayload(['date' => '2026-09-22']))
        ->assertJsonValidationErrors('date');
});

it('lets the patient leave the list, but not touch someone else\'s entry', function (): void {
    $this->actingAsPortal($this->patient);
    $mine = $this->postJson(route('api.v1.waitlist.store'), waitlistPayload())->json('data.id');

    $someoneElse = WaitlistEntry::factory()->create(['doctor_id' => $this->doctor->id]);

    $this->deleteJson(route('api.v1.waitlist.destroy', $someoneElse->id))->assertNotFound();
    $this->deleteJson(route('api.v1.waitlist.destroy', $mine))->assertOk();

    expect(WaitlistEntry::count())->toBe(1);
});

it('tells waiting patients when the patient holding the slot cancels', function (): void {
    Notification::fake();
    $waiting = waitingPatient();
    $appointment = heldSlotOnTheDay();

    $this->actingAsPortal($appointment->patient)
        ->postJson(route('api.v1.appointments.cancel', $appointment))
        ->assertOk();

    expect(slotNoticesFor($waiting))->toBe(1)
        ->and(WaitlistEntry::firstWhere('patient_id', $waiting->id)->notified_at)->not->toBeNull();
});

it('tells waiting patients when the clinic cancels', function (): void {
    Notification::fake();
    $waiting = waitingPatient();
    $appointment = heldSlotOnTheDay();

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.staff.appointments.cancel', $appointment), ['reason' => 'الطبيبة مسافرة'])
        ->assertOk();

    expect(slotNoticesFor($waiting))->toBe(1);
});

it('tells waiting patients when an unpaid hold lapses', function (): void {
    Notification::fake();
    $waiting = waitingPatient();
    heldSlotOnTheDay(AppointmentStatus::PendingPayment);

    $this->travel(31)->minutes();
    $this->artisan('appointments:release-expired-holds');

    expect(slotNoticesFor($waiting))->toBe(1);
});

it('tells each waiting patient only once', function (): void {
    Notification::fake();
    $waiting = waitingPatient();

    foreach (range(1, 2) as $ignored) {
        $appointment = heldSlotOnTheDay();
        $this->actingAsPortal($appointment->patient)
            ->postJson(route('api.v1.appointments.cancel', $appointment))
            ->assertOk();
    }

    expect(slotNoticesFor($waiting))->toBe(1);
});

it('does not tell patients waiting on another day or another doctor', function (): void {
    Notification::fake();
    $otherDay = User::factory()->patient()->create();
    WaitlistEntry::factory()->create([
        'patient_id' => $otherDay->id,
        'doctor_id' => $this->doctor->id,
        'date' => '2026-09-21',
    ]);
    $otherDoctor = User::factory()->patient()->create();
    WaitlistEntry::factory()->create(['patient_id' => $otherDoctor->id, 'date' => $this->day]);

    $appointment = heldSlotOnTheDay();
    $this->actingAsPortal($appointment->patient)
        ->postJson(route('api.v1.appointments.cancel', $appointment));

    expect(slotNoticesFor($otherDay))->toBe(0)
        ->and(slotNoticesFor($otherDoctor))->toBe(0);
});

it('keeps clinic staff off the patient waitlist', function (): void {
    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.waitlist.store'), waitlistPayload())
        ->assertForbidden();
});
