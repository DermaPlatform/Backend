<?php

use App\Enums\AuditAction;
use App\Enums\NotificationKind;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStanding;
use App\Enums\SubscriptionStatus;
use App\Models\AuditLog;
use App\Models\SubscriptionRenewal;
use App\Models\User;
use App\Notifications\ClinicUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * The doctor renews by uploading a receipt; the admin only approves.
 */
beforeEach(function (): void {
    $this->timezone = config('beauty.clinic_timezone');
    $this->travelTo(CarbonImmutable::parse('2026-09-14 12:00', $this->timezone));

    Storage::fake(config('beauty.uploads.private_disk'));

    $this->doctor = User::factory()->doctor()->create();
    $this->doctor->doctorProfile->update([
        'subscription_status' => SubscriptionStatus::Active,
        'subscription_ends_at' => CarbonImmutable::parse('2026-09-20 23:59:59', $this->timezone)->utc(),
    ]);
    $this->admin = User::factory()->admin()->create();
});

function sendRenewal(array $overrides = []): TestResponse
{
    return test()->actingAsPortal(test()->doctor)
        ->postJson(route('api.v1.doctor.subscription.renewals.store'), [
            'months' => 3,
            'receipt' => UploadedFile::fake()->image('transfer.jpg'),
            'method' => 'bank_transfer',
            'reference' => 'TRX-1',
            ...$overrides,
        ]);
}

it('shows the doctor where their subscription stands', function (): void {
    $this->actingAsPortal($this->doctor)
        ->getJson(route('api.v1.doctor.subscription.show'))
        ->assertOk()
        ->assertJsonPath('data.status', SubscriptionStanding::Active->value)
        ->assertJsonPath('data.has_pending_renewal', false);
});

it('files the receipt privately and tells the admins', function (): void {
    Notification::fake();

    sendRenewal()->assertCreated()->assertJsonPath('data.status', PaymentStatus::Submitted->value);

    $renewal = SubscriptionRenewal::firstOrFail();
    Storage::disk(config('beauty.uploads.private_disk'))->assertExists($renewal->receipt_path);

    Notification::assertSentTo(
        $this->admin,
        ClinicUpdate::class,
        fn (ClinicUpdate $notice) => $notice->toArray($this->admin)['kind'] === NotificationKind::SubscriptionRenewalSubmitted->value,
    );
});

it('refuses a second receipt while one is waiting', function (): void {
    sendRenewal()->assertCreated();

    sendRenewal()->assertUnprocessable()->assertJsonValidationErrors('receipt');
});

it('validates months and the file', function (): void {
    sendRenewal(['months' => 0])->assertJsonValidationErrors('months');
    sendRenewal(['months' => 13])->assertJsonValidationErrors('months');
    sendRenewal(['receipt' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain')])
        ->assertJsonValidationErrors('receipt');
});

it('extends from the current end date when the doctor renews early', function (): void {
    Notification::fake();
    $renewalId = sendRenewal()->json('data.id');

    $this->actingAsPortal($this->admin)
        ->postJson(route('api.v1.admin.subscription-renewals.approve', $renewalId))
        ->assertOk()
        ->assertJsonPath('data.status', PaymentStatus::Verified->value);

    $profile = $this->doctor->doctorProfile->refresh();

    expect($profile->subscription_ends_at->timezone($this->timezone)->toDateString())->toBe('2026-12-20')
        ->and($profile->subscription_status)->toBe(SubscriptionStatus::Active)
        ->and(AuditLog::where('action', AuditAction::SubscriptionRenewalApproved)->count())->toBe(1);

    Notification::assertSentTo($this->doctor, ClinicUpdate::class);
});

it('extends from today for a doctor who already lapsed, and brings them back', function (): void {
    $this->doctor->doctorProfile->update([
        'subscription_status' => SubscriptionStatus::Expired,
        'subscription_ends_at' => CarbonImmutable::parse('2026-08-01', $this->timezone),
    ]);
    $renewalId = sendRenewal(['months' => 1])->json('data.id');

    $this->actingAsPortal($this->admin)
        ->postJson(route('api.v1.admin.subscription-renewals.approve', $renewalId))
        ->assertOk();

    $profile = $this->doctor->doctorProfile->refresh();

    expect($profile->subscription_ends_at->timezone($this->timezone)->toDateString())->toBe('2026-10-14')
        ->and($profile->hasActiveSubscription())->toBeTrue();
});

it('leaves the subscription alone when the receipt is rejected, and lets the doctor try again', function (): void {
    $before = $this->doctor->doctorProfile->subscription_ends_at;
    $renewalId = sendRenewal()->json('data.id');

    $this->actingAsPortal($this->admin)
        ->postJson(route('api.v1.admin.subscription-renewals.reject', $renewalId), ['reason' => 'المبلغ ناقص'])
        ->assertOk()
        ->assertJsonPath('data.rejection_reason', 'المبلغ ناقص');

    expect($this->doctor->doctorProfile->refresh()->subscription_ends_at->eq($before))->toBeTrue();

    sendRenewal()->assertCreated();
});

it('will not decide the same renewal twice', function (): void {
    $renewalId = sendRenewal()->json('data.id');
    $this->actingAsPortal($this->admin);

    $this->postJson(route('api.v1.admin.subscription-renewals.approve', $renewalId))->assertOk();
    $this->postJson(route('api.v1.admin.subscription-renewals.approve', $renewalId))->assertUnprocessable();
    $this->postJson(route('api.v1.admin.subscription-renewals.reject', $renewalId), ['reason' => 'x'])
        ->assertUnprocessable();

    expect($this->doctor->doctorProfile->refresh()->subscription_ends_at->timezone($this->timezone)->toDateString())
        ->toBe('2026-12-20');
});

it('lists waiting renewals for the admin', function (): void {
    sendRenewal();

    $this->actingAsPortal($this->admin)
        ->getJson(route('api.v1.admin.subscription-renewals.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.doctor.id', $this->doctor->id);
});

it('shows the receipt to its doctor and the admin only', function (): void {
    $renewal = SubscriptionRenewal::find(sendRenewal()->json('data.id'));

    $this->actingAsPortal($this->doctor)
        ->get(route('api.v1.subscription-renewals.receipt.show', $renewal))
        ->assertOk();

    $this->actingAsPortal(User::factory()->doctor()->create())
        ->getJson(route('api.v1.subscription-renewals.receipt.show', $renewal))
        ->assertForbidden();

    $this->actingAsPortal(User::factory()->secretary($this->doctor)->create())
        ->getJson(route('api.v1.subscription-renewals.receipt.show', $renewal))
        ->assertForbidden();
});
