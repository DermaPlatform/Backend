<?php

use App\Enums\ApplicationStatus;
use App\Enums\AuditAction;
use App\Enums\NotificationKind;
use App\Enums\SubscriptionStanding;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\DoctorApplication;
use App\Models\User;
use App\Notifications\ClinicUpdate;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/**
 * Doctors apply on their own; approving opens the account and the doctor
 * sets their own password.
 */
beforeEach(function (): void {
    $this->admin = User::factory()->admin()->create();
});

function applicationPayload(array $overrides = []): array
{
    return [
        'name' => 'د. هبة الريّس',
        'email' => 'Heba@Example.com',
        'phone' => '0599777666',
        'specialty' => 'طب التجميل',
        'clinic_name' => 'عيادة هبة',
        'city' => 'غزة',
        'message' => 'أرغب بالانضمام للمنصة.',
        ...$overrides,
    ];
}

it('takes an application from a visitor and tells the admins', function (): void {
    Notification::fake();

    $this->postJson(route('api.v1.doctor-applications.store'), applicationPayload())
        ->assertCreated()
        ->assertJsonMissingPath('data');

    $application = DoctorApplication::firstOrFail();

    expect($application->email)->toBe('heba@example.com')
        ->and($application->status)->toBe(ApplicationStatus::Pending)
        ->and(User::where('email', 'heba@example.com')->exists())->toBeFalse();

    Notification::assertSentTo(
        $this->admin,
        ClinicUpdate::class,
        fn (ClinicUpdate $notice) => $notice->toArray($this->admin)['kind'] === NotificationKind::DoctorApplicationSubmitted->value,
    );
});

it('refuses details already on an account or on a waiting application', function (): void {
    User::factory()->patient()->create(['email' => 'taken@example.com']);
    DoctorApplication::factory()->create(['phone' => '0599000111']);

    $this->postJson(route('api.v1.doctor-applications.store'), applicationPayload(['email' => 'taken@example.com']))
        ->assertJsonValidationErrors('email');

    $this->postJson(route('api.v1.doctor-applications.store'), applicationPayload(['phone' => '0599000111']))
        ->assertJsonValidationErrors('phone');
});

it('allows applying again after a rejection', function (): void {
    DoctorApplication::factory()->create([
        'email' => 'heba@example.com',
        'status' => ApplicationStatus::Rejected,
    ]);

    $this->postJson(route('api.v1.doctor-applications.store'), applicationPayload())->assertCreated();
});

it('opens a doctor account on a trial when approved and emails a password link', function (): void {
    Notification::fake();
    $application = DoctorApplication::factory()->create(['email' => 'heba@example.com', 'specialty' => 'طب التجميل']);

    $this->actingAsPortal($this->admin)
        ->postJson(route('api.v1.admin.doctor-applications.approve', $application))
        ->assertOk()
        ->assertJsonPath('data.status', ApplicationStatus::Approved->value);

    $doctor = User::where('email', 'heba@example.com')->firstOrFail();

    expect($doctor->role)->toBe(UserRole::Doctor)
        ->and($doctor->doctorProfile->specialty)->toBe('طب التجميل')
        ->and($doctor->doctorProfile->subscriptionStanding())->toBe(SubscriptionStanding::Trial)
        ->and($application->refresh()->doctor_id)->toBe($doctor->id)
        ->and(AuditLog::where('action', AuditAction::DoctorApplicationApproved)->count())->toBe(1);

    Notification::assertSentTo($doctor, ResetPassword::class);
});

it('rejects an application with a reason and opens nothing', function (): void {
    $application = DoctorApplication::factory()->create();

    $this->actingAsPortal($this->admin)
        ->postJson(route('api.v1.admin.doctor-applications.reject', $application), ['reason' => 'التخصص غير مدعوم'])
        ->assertOk()
        ->assertJsonPath('data.status', ApplicationStatus::Rejected->value);

    expect(User::where('email', $application->email)->exists())->toBeFalse();
});

it('refuses to approve once the email has been taken in the meantime', function (): void {
    $application = DoctorApplication::factory()->create(['email' => 'late@example.com']);
    User::factory()->patient()->create(['email' => 'late@example.com']);

    $this->actingAsPortal($this->admin)
        ->postJson(route('api.v1.admin.doctor-applications.approve', $application))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect($application->refresh()->status)->toBe(ApplicationStatus::Pending);
});

it('will not decide an application twice', function (): void {
    $application = DoctorApplication::factory()->create();
    $this->actingAsPortal($this->admin);

    $this->postJson(route('api.v1.admin.doctor-applications.approve', $application))->assertOk();
    $this->postJson(route('api.v1.admin.doctor-applications.approve', $application))->assertUnprocessable();
    $this->postJson(route('api.v1.admin.doctor-applications.reject', $application), ['reason' => 'x'])
        ->assertUnprocessable();

    expect(User::where('role', UserRole::Doctor)->count())->toBe(1);
});

it('lists waiting applications for the admin, oldest first', function (): void {
    $older = DoctorApplication::factory()->create(['created_at' => now()->subDay()]);
    DoctorApplication::factory()->create();
    DoctorApplication::factory()->create(['status' => ApplicationStatus::Rejected]);

    $this->actingAsPortal($this->admin)
        ->getJson(route('api.v1.admin.doctor-applications.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $older->id);
});
