<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\DoctorSchedule;
use App\Models\Service;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Stage 2 of the assistant: booking, moving and cancelling through function
 * calls. Gemini is faked; the functions run for real against the database.
 *
 * Changes need the patient's confirmation, enforced by the server: the first
 * call only proposes, and the same call in a later turn carries it out.
 */
beforeEach(function (): void {
    Http::preventStrayRequests();

    $this->timezone = config('beauty.clinic_timezone');
    $this->travelTo(CarbonImmutable::parse('2026-09-14 08:00', $this->timezone));

    $this->patient = User::factory()->patient()->create();
    $this->doctor = User::factory()->doctor()->create(['name' => 'د. رنا خليل']);
    $this->service = Service::factory()->create(['name' => 'هيدرافيشل']);
    $this->doctor->offeredServices()->attach($this->service->id, [
        'price' => 180,
        'duration_minutes' => 30,
        'is_active' => true,
    ]);

    // Sunday 2026-09-20, 09:00-12:00.
    DoctorSchedule::factory()->create([
        'doctor_id' => $this->doctor->id,
        'weekday' => 0,
        'starts_at' => '09:00:00',
        'ends_at' => '12:00:00',
        'slot_minutes' => 30,
    ]);
});

/**
 * Queue Gemini turns. A string is a text reply; an array is a function call.
 */
function geminiTurns(string|array ...$turns): void
{
    $sequence = Http::sequence();

    foreach ($turns as $turn) {
        $part = is_string($turn) ? ['text' => $turn] : ['functionCall' => $turn, 'thoughtSignature' => 'sig-'.$turn['name']];
        $sequence->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], 'finishReason' => 'STOP']]]);
    }

    Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);
}

function patientSays(string $message, ?User $patient = null): TestResponse
{
    return test()->actingAsPortal($patient ?? test()->patient)
        ->postJson(route('api.v1.assistant.messages.store'), ['message' => $message]);
}

/**
 * What the assistant's functions answered, in the order they ran.
 *
 * @return array<int, array<string, mixed>>
 */
function functionResponses(): array
{
    $responses = [];

    foreach (Http::recorded() as [$request]) {
        $last = collect($request['contents'])->last();

        foreach ($last['parts'] as $part) {
            if (isset($part['functionResponse'])) {
                $responses[] = $part['functionResponse'];
            }
        }
    }

    return array_values(array_unique($responses, SORT_REGULAR));
}

function bookingCall(array $overrides = []): array
{
    return ['name' => 'book_appointment', 'args' => [
        'doctor_id' => test()->doctor->id,
        'service_id' => test()->service->id,
        'start_time' => '2026-09-20 10:00',
        ...$overrides,
    ]];
}

function ownAppointment(array $overrides = []): Appointment
{
    $start = CarbonImmutable::parse('2026-09-20 10:00', test()->timezone);

    return Appointment::factory()->approved()->create([
        'patient_id' => test()->patient->id,
        'doctor_id' => test()->doctor->id,
        'service_id' => test()->service->id,
        'start_at' => $start,
        'end_at' => $start->addMinutes(30),
        ...$overrides,
    ]);
}

/* ------------------------------ availability ------------------------------ */

it('offers only the times check_availability finds free', function (): void {
    Appointment::factory()->approved()->create([
        'doctor_id' => $this->doctor->id,
        'start_at' => CarbonImmutable::parse('2026-09-20 10:00', $this->timezone),
        'end_at' => CarbonImmutable::parse('2026-09-20 10:30', $this->timezone),
    ]);

    geminiTurns(
        ['name' => 'check_availability', 'args' => ['doctor_id' => $this->doctor->id, 'service_id' => $this->service->id, 'date' => '2026-09-20']],
        'المتاح: 9:00، 9:30، 10:30...',
    );

    patientSays('بدي هيدرافيشل يوم الأحد')->assertCreated();

    $result = functionResponses()[0]['response'];

    expect($result['available_times'])->toBe(['09:00', '09:30', '10:30', '11:00', '11:30'])
        ->and($result['price'])->toBe('180.00')
        ->and($result['duration_minutes'])->toBe(30);
});

it('only offers start times with room for the whole visit', function (): void {
    $this->doctor->offeredServices()->updateExistingPivot($this->service->id, ['duration_minutes' => 60]);
    Appointment::factory()->approved()->create([
        'doctor_id' => $this->doctor->id,
        'start_at' => CarbonImmutable::parse('2026-09-20 10:00', $this->timezone),
        'end_at' => CarbonImmutable::parse('2026-09-20 10:30', $this->timezone),
    ]);

    geminiTurns(
        ['name' => 'check_availability', 'args' => ['doctor_id' => $this->doctor->id, 'service_id' => $this->service->id, 'date' => '2026-09-20']],
        'تمام',
    );

    patientSays('متى في وقت؟')->assertCreated();

    expect(functionResponses()[0]['response']['available_times'])->toBe(['09:00', '10:30', '11:00']);
});

it('says when the doctor does not work that day', function (): void {
    geminiTurns(
        ['name' => 'check_availability', 'args' => ['doctor_id' => $this->doctor->id, 'service_id' => $this->service->id, 'date' => '2026-09-19']],
        'الطبيبة لا تداوم السبت.',
    );

    patientSays('السبت؟')->assertCreated();

    expect(functionResponses()[0]['response']['available_times'])->toBe([])
        ->and(functionResponses()[0]['response']['note'])->toContain('does not work');
});

/* ------------------------- booking and confirmation ------------------------ */

it('only proposes a booking on the first call, with the details to show', function (): void {
    geminiTurns(bookingCall(), 'هل تؤكدون الحجز الأحد الساعة 10:00 بسعر 180 ₪؟');

    patientSays('احجزلي الأحد الساعة 10')->assertCreated()->assertJsonPath('data.actions', []);

    $result = functionResponses()[0]['response'];

    expect(Appointment::count())->toBe(0)
        ->and($result['needs_confirmation'])->toBeTrue()
        ->and($result['details']['start'])->toBe('2026-09-20 10:00')
        ->and($result['details']['price'])->toBe('180.00')
        ->and($result['details']['doctor'])->toBe('د. رنا خليل');
});

it('books when the same booking comes back after the patient said yes, with a pay button', function (): void {
    geminiTurns(
        bookingCall(), 'هل تؤكدون الحجز الأحد الساعة 10:00؟',
        bookingCall(), 'تم حجز موعدكم الأحد الساعة 10:00.',
    );

    patientSays('احجزلي الأحد الساعة 10')->assertCreated();
    $reply = patientSays('نعم أكّد')->assertCreated();

    $appointment = Appointment::sole();

    expect($appointment->patient_id)->toBe($this->patient->id)
        ->and($appointment->status)->toBe(AppointmentStatus::PendingPayment)
        ->and($appointment->start_at->eq(CarbonImmutable::parse('2026-09-20 10:00', $this->timezone)))->toBeTrue()
        ->and($appointment->price)->toBe('180.00')
        ->and(AssistantConversation::sole()->pending_action)->toBeNull();

    $reply->assertJsonPath('data.actions.0.type', 'pay_appointment')
        ->assertJsonPath('data.actions.0.appointment_id', $appointment->id);
});

it('does not book a time the patient was never shown, even when they say yes', function (): void {
    // The patient was offered a list of times, said "yes" without picking one,
    // and the model reached for the first time on its own.
    geminiTurns(bookingCall(['start_time' => '2026-09-20 09:00']), 'هل تؤكدون الساعة 09:00؟');

    patientSays('نعم أكّد الحجز')->assertCreated();

    expect(Appointment::count())->toBe(0)
        ->and(functionResponses()[0]['response']['needs_confirmation'])->toBeTrue();
});

it('does not let the model confirm its own proposal within one turn', function (): void {
    geminiTurns(bookingCall(), bookingCall(), 'تم؟');

    patientSays('احجزلي الساعة 10')->assertCreated();

    // The second call's answer is the last part of the third request.
    $secondAnswer = collect(Http::recorded()[2][0]['contents'])->last()['parts'][0]['functionResponse']['response'];

    expect(Appointment::count())->toBe(0)
        ->and($secondAnswer['needs_confirmation'] ?? null)->toBeTrue();
});

it('asks again when the confirmed booking differs from the one proposed', function (): void {
    geminiTurns(
        bookingCall(), 'هل تؤكدون الساعة 10:00؟',
        bookingCall(['start_time' => '2026-09-20 11:00']), 'هل تؤكدون الساعة 11:00؟',
    );

    patientSays('الساعة 10')->assertCreated();
    patientSays('لا، خليه 11')->assertCreated();

    expect(Appointment::count())->toBe(0)
        ->and(AssistantConversation::sole()->pending_action['signature'])->toContain('11:00');
});

it('lets a proposal lapse after a while', function (): void {
    geminiTurns(
        bookingCall(), 'هل تؤكدون؟',
        bookingCall(), 'هل تؤكدون؟',
    );

    patientSays('الساعة 10')->assertCreated();
    $this->travel(16)->minutes();
    patientSays('نعم')->assertCreated();

    expect(Appointment::count())->toBe(0);
});

it('does not carry a proposal into a new conversation', function (): void {
    geminiTurns(
        bookingCall(), 'هل تؤكدون؟',
        bookingCall(), 'هل تؤكدون؟',
    );

    patientSays('الساعة 10')->assertCreated();
    $this->postJson(route('api.v1.assistant.reset'))->assertOk();
    patientSays('نعم')->assertCreated();

    expect(Appointment::count())->toBe(0);
});

it('refuses a time that is not free before asking to confirm it', function (): void {
    geminiTurns(bookingCall(['start_time' => '2026-09-20 20:00']), 'هذا الوقت غير متاح.');

    patientSays('الساعة 8 مساءً')->assertCreated();

    expect(Appointment::count())->toBe(0)
        ->and(functionResponses()[0]['response']['error'])->toContain('not available')
        ->and(AssistantConversation::sole()->pending_action)->toBeNull();
});

it('keeps the limit on unpaid bookings', function (): void {
    config(['beauty.max_open_holds_per_patient' => 1]);
    Appointment::factory()->pendingPayment()->create(['patient_id' => $this->patient->id]);

    geminiTurns(
        bookingCall(), 'هل تؤكدون؟',
        bookingCall(), 'لديكم حجز غير مدفوع.',
    );

    patientSays('الساعة 10')->assertCreated();
    patientSays('نعم')->assertCreated();

    expect(Appointment::where('doctor_id', $this->doctor->id)->count())->toBe(0)
        ->and(functionResponses()[1]['response']['error'])->toContain('unpaid');
});

/* ------------------------ listing, moving, cancelling ----------------------- */

it('lists only the patient\'s own upcoming appointments', function (): void {
    $mine = ownAppointment();
    Appointment::factory()->approved()->create(['doctor_id' => $this->doctor->id]);
    ownAppointment([
        'status' => AppointmentStatus::Cancelled,
        'start_at' => CarbonImmutable::parse('2026-09-20 11:00', $this->timezone),
        'end_at' => CarbonImmutable::parse('2026-09-20 11:30', $this->timezone),
    ]);

    geminiTurns(['name' => 'list_my_appointments', 'args' => []], 'لديكم موعد واحد.');

    patientSays('شو مواعيدي؟')->assertCreated();

    $listed = functionResponses()[0]['response']['appointments'];

    expect($listed)->toHaveCount(1)
        ->and($listed[0]['appointment_id'])->toBe($mine->id)
        ->and($listed[0]['start'])->toBe('2026-09-20 10:00')
        ->and($listed[0]['can_cancel'])->toBeTrue();
});

it('cancels the patient\'s appointment after they confirm', function (): void {
    $appointment = ownAppointment();
    $cancel = ['name' => 'cancel_appointment', 'args' => ['appointment_id' => $appointment->id]];

    geminiTurns($cancel, 'هل تؤكدون الإلغاء؟', $cancel, 'تم إلغاء الموعد.');

    patientSays('ألغِ موعدي')->assertCreated();
    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Approved);

    patientSays('نعم')->assertCreated()->assertJsonPath('data.actions.0.type', 'view_appointments');
    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Cancelled);
});

it('moves the patient\'s appointment after they confirm', function (): void {
    $appointment = ownAppointment();
    $move = ['name' => 'reschedule_appointment', 'args' => ['appointment_id' => $appointment->id, 'new_start_time' => '2026-09-20 11:00']];

    geminiTurns($move, 'هل تؤكدون النقل إلى 11:00؟', $move, 'تم النقل.');

    patientSays('انقله للساعة 11')->assertCreated();
    expect($appointment->refresh()->reschedule_count)->toBe(0);

    patientSays('نعم')->assertCreated();

    expect($appointment->refresh()->start_at->eq(CarbonImmutable::parse('2026-09-20 11:00', $this->timezone)))->toBeTrue()
        ->and($appointment->reschedule_count)->toBe(1);
});

it('cannot touch another patient\'s appointment', function (): void {
    $someoneElses = Appointment::factory()->approved()->create([
        'doctor_id' => $this->doctor->id,
        'start_at' => CarbonImmutable::parse('2026-09-20 10:00', $this->timezone),
        'end_at' => CarbonImmutable::parse('2026-09-20 10:30', $this->timezone),
    ]);

    geminiTurns(
        ['name' => 'cancel_appointment', 'args' => ['appointment_id' => $someoneElses->id]],
        ['name' => 'reschedule_appointment', 'args' => ['appointment_id' => $someoneElses->id, 'new_start_time' => '2026-09-20 11:00']],
        'لم أجد هذا الموعد.',
    );

    patientSays('ألغِ الموعد رقم كذا')->assertCreated();

    expect($someoneElses->refresh()->status)->toBe(AppointmentStatus::Approved)
        ->and(functionResponses()[0]['response']['error'])->toContain('No such appointment')
        ->and(functionResponses()[1]['response']['error'])->toContain('No such appointment');
});

it('refuses to move or cancel inside the notice period, without asking first', function (): void {
    $appointment = ownAppointment();
    $this->travelTo(CarbonImmutable::parse('2026-09-20 06:00', $this->timezone));

    geminiTurns(
        ['name' => 'cancel_appointment', 'args' => ['appointment_id' => $appointment->id]],
        ['name' => 'reschedule_appointment', 'args' => ['appointment_id' => $appointment->id, 'new_start_time' => '2026-09-20 11:00']],
        'لا يمكن التعديل قبل أقل من 24 ساعة.',
    );

    patientSays('ألغِ موعد اليوم')->assertCreated();

    expect($appointment->refresh()->status)->toBe(AppointmentStatus::Approved)
        ->and(functionResponses()[0]['response']['error'])->toContain('24 hours')
        ->and(functionResponses()[1]['response']['error'])->toContain('24 hours')
        ->and(AssistantConversation::sole()->pending_action)->toBeNull();
});

/* -------------------------------- plumbing --------------------------------- */

it('sends the model\'s own turn back untouched, signature included', function (): void {
    geminiTurns(['name' => 'list_my_appointments', 'args' => [], 'id' => 'call-1'], 'لا توجد مواعيد.');

    patientSays('مواعيدي؟')->assertCreated();

    $second = Http::recorded()[1][0]['contents'];
    $modelTurn = $second[count($second) - 2];
    $answer = $second[count($second) - 1];

    expect($modelTurn['role'])->toBe('model')
        ->and($modelTurn['parts'][0]['thoughtSignature'])->toBe('sig-list_my_appointments')
        ->and($answer['parts'][0]['functionResponse']['id'])->toBe('call-1')
        ->and($answer['parts'][0]['functionResponse']['name'])->toBe('list_my_appointments');
});

it('sends a call with no arguments back with an object, not a list', function (): void {
    geminiTurns(['name' => 'list_my_appointments', 'args' => new stdClass], 'لا توجد مواعيد.');

    patientSays('مواعيدي؟')->assertCreated();

    $body = Http::recorded()[1][0]->body();

    expect($body)->toContain('"args":{}')
        ->and($body)->not->toContain('"args":[]');
});

it('stops a model that keeps calling functions, without storing anything', function (): void {
    geminiTurns(...array_fill(0, 8, ['name' => 'list_my_appointments', 'args' => []]));

    patientSays('مواعيدي؟')->assertStatus(503);

    expect(AssistantMessage::count())->toBe(0);
    Http::assertSentCount(6);
});

it('keeps a booking that went through even if the model fails afterwards', function (): void {
    $call = fn (): array => ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => bookingCall()]]]]]];
    $sequence = Http::sequence()
        ->push($call())
        ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'هل تؤكدون؟']]]]]])
        ->push($call())
        ->push(['error' => ['message' => 'quota']], 429);
    Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);

    patientSays('الساعة 10')->assertCreated();
    $reply = patientSays('نعم أكّد')->assertCreated();

    $appointment = Appointment::sole();

    $reply->assertJsonPath('data.actions.0.type', 'pay_appointment')
        ->assertJsonPath('data.actions.0.appointment_id', $appointment->id);

    expect($reply->json('data.content'))->toContain('مواعيدي');
});

it('retries once when the AI service stalls or errors', function (): void {
    $sequence = Http::sequence()
        ->push(['error' => ['message' => 'unavailable']], 503)
        ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'أهلاً']]]]]]);
    Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);

    patientSays('مرحبا')->assertCreated()->assertJsonPath('data.content', 'أهلاً');

    Http::assertSentCount(2);
});

it('does not retry when the free quota is used up', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'quota']], 429)]);

    patientSays('مرحبا')->assertStatus(503);

    Http::assertSentCount(1);
});

it('leaves doctors with nothing to book out of what the model knows', function (): void {
    User::factory()->doctor()->create(['name' => 'د. بلا خدمات']);
    geminiTurns('أهلاً');

    patientSays('من الأطباء؟')->assertCreated();

    $system = Http::recorded()[0][0]['systemInstruction']['parts'][0]['text'];

    expect($system)->toContain('د. رنا خليل')
        ->and($system)->not->toContain('د. بلا خدمات');
});

it('declares every function to the model, with no self-confirmation flag', function (): void {
    geminiTurns('أهلاً');

    patientSays('مرحبا')->assertCreated();

    $declarations = collect(Http::recorded()[0][0]['tools'][0]['functionDeclarations']);

    expect($declarations->pluck('name')->all())->toBe([
        'check_availability',
        'book_appointment',
        'list_my_appointments',
        'reschedule_appointment',
        'cancel_appointment',
    ])->and(json_encode($declarations->all()))->not->toContain('patient_confirmed');
});
