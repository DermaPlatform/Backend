<?php

namespace App\Services\Assistant;

use App\Enums\AppointmentStatus;
use App\Exceptions\BookingNotAllowedException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Service;
use App\Models\User;
use App\Services\AvailabilityService;
use App\Services\BookingService;
use App\Services\CancellationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * What the assistant may do for the patient, as functions the model calls.
 *
 * Every function acts as the signed in patient and goes through the same
 * services and policies as the patient's own screens, so the assistant can
 * never do more than the patient could: the notice period, the reschedule
 * cap, the unpaid hold allowance and the working hours all still apply.
 *
 * Results go back to the model as plain data. A refusal comes back as an
 * "error" for the model to explain; it is never thrown past this class.
 *
 * Booking, moving and cancelling are confirmed here, not left to the model.
 * The first call only records the exact change and hands its details back to
 * be shown to the patient. The change runs when the same call arrives again
 * in a later turn, which means the patient has seen those exact details and
 * answered. A model that books a time the patient never saw, or confirms on
 * its own within one turn, gets asked to confirm instead.
 */
class AssistantTools
{
    /**
     * How long a proposed change waits for the patient's answer.
     */
    private const PENDING_MINUTES = 15;

    /**
     * Buttons for the front end to show under the reply, collected while the
     * tools run.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $actions = [];

    private ?AssistantConversation $conversation = null;

    /**
     * Which patient message of the conversation is being answered. A change
     * proposed while answering one message is confirmed while answering a
     * later one.
     */
    private int $turn = 0;

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly BookingService $booking,
        private readonly CancellationService $cancellation,
    ) {}

    /**
     * Start answering a new patient message in this conversation.
     */
    public function beginTurn(AssistantConversation $conversation): void
    {
        $this->conversation = $conversation;
        $this->turn = $conversation->messages()->where('role', AssistantMessage::ROLE_USER)->count() + 1;
        $this->actions = [];
    }

    /**
     * Function declarations in the Gemini API's schema format.
     *
     * @return array<int, array<string, mixed>>
     */
    public function declarations(): array
    {
        $confirmation = ' The first call does not change anything: it returns needs_confirmation with the details to show the patient. Call it again with exactly the same arguments only after the patient says yes in their next message.';

        return [
            [
                'name' => 'check_availability',
                'description' => 'Free start times for one service with one doctor on one day. Call it before offering times; never invent times.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'doctor_id' => ['type' => 'INTEGER'],
                        'service_id' => ['type' => 'INTEGER'],
                        'date' => ['type' => 'STRING', 'description' => 'Clinic date, YYYY-MM-DD.'],
                    ],
                    'required' => ['doctor_id', 'service_id', 'date'],
                ],
            ],
            [
                'name' => 'book_appointment',
                'description' => 'Book an appointment for the patient at a time they chose. The slot is then held while they pay.'.$confirmation,
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'doctor_id' => ['type' => 'INTEGER'],
                        'service_id' => ['type' => 'INTEGER'],
                        'start_time' => ['type' => 'STRING', 'description' => 'Clinic time, YYYY-MM-DD HH:MM, one the patient picked from check_availability.'],
                    ],
                    'required' => ['doctor_id', 'service_id', 'start_time'],
                ],
            ],
            [
                'name' => 'list_my_appointments',
                'description' => "The patient's upcoming open appointments, with their ids and whether each can still be cancelled or moved.",
            ],
            [
                'name' => 'reschedule_appointment',
                'description' => "Move one of the patient's appointments to a new time with the same doctor. Check the new time with check_availability first.".$confirmation,
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'appointment_id' => ['type' => 'INTEGER'],
                        'new_start_time' => ['type' => 'STRING', 'description' => 'Clinic time, YYYY-MM-DD HH:MM.'],
                    ],
                    'required' => ['appointment_id', 'new_start_time'],
                ],
            ],
            [
                'name' => 'cancel_appointment',
                'description' => "Cancel one of the patient's appointments.".$confirmation,
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'appointment_id' => ['type' => 'INTEGER'],
                        'reason' => ['type' => 'STRING'],
                    ],
                    'required' => ['appointment_id'],
                ],
            ],
        ];
    }

    /**
     * Run one function call for the patient.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function run(User $patient, string $name, array $args): array
    {
        try {
            return match ($name) {
                'check_availability' => $this->checkAvailability($args),
                'book_appointment' => $this->bookAppointment($patient, $args),
                'list_my_appointments' => $this->listMyAppointments($patient),
                'reschedule_appointment' => $this->rescheduleAppointment($patient, $args),
                'cancel_appointment' => $this->cancelAppointment($patient, $args),
                default => ['error' => "Unknown function {$name}."],
            };
        } catch (BookingNotAllowedException|SlotUnavailableException $exception) {
            return ['error' => $exception->getMessage()];
        }
    }

    /**
     * Buttons collected so far, then forgotten, so one reply's buttons never
     * leak into the next.
     *
     * @return array<int, array<string, mixed>>
     */
    public function takeActions(): array
    {
        $actions = $this->actions;
        $this->actions = [];

        return $actions;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function checkAvailability(array $args): array
    {
        [$doctor, $service, $duration, $price] = $this->offering($args);

        if (is_array($doctor)) {
            return $doctor;
        }

        $date = $this->parseDate($args['date'] ?? null);

        if ($date === null) {
            return ['error' => 'The date must be YYYY-MM-DD.'];
        }

        $today = CarbonImmutable::now(config('beauty.clinic_timezone'))->startOfDay();

        if ($date->lessThan($today) || $date->greaterThan($today->addDays((int) config('beauty.max_booking_days_ahead')))) {
            return ['error' => 'That date is outside the booking window.'];
        }

        $slots = $this->availability->slotsFor($doctor, $date);
        $times = $this->freeStartTimes($slots, $duration);

        return [
            'doctor' => $doctor->name,
            'service' => $service->name,
            'date' => $date->toDateString(),
            'weekday' => $date->locale('ar')->dayName,
            'duration_minutes' => $duration,
            'price' => $price,
            'available_times' => $times,
            'note' => $slots === []
                ? 'The doctor does not work on this day.'
                : ($times === [] ? 'The day is fully booked.' : null),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function bookAppointment(User $patient, array $args): array
    {
        if (Gate::forUser($patient)->denies('create', Appointment::class)) {
            return ['error' => 'This account cannot book appointments.'];
        }

        [$doctor, $service, $duration, $price] = $this->offering($args);

        if (is_array($doctor)) {
            return $doctor;
        }

        $startAt = $this->parseClinicTime($args['start_time'] ?? null);

        if ($startAt === null) {
            return ['error' => 'The start time must be YYYY-MM-DD HH:MM.'];
        }

        /*
         * Checked before asking, so the patient is never asked to confirm a
         * time that is already gone.
         */
        if (! in_array($startAt->format('H:i'), $this->freeStartTimes($this->availability->slotsFor($doctor, $startAt), $duration), true)) {
            return ['error' => 'That time is not available. Check availability and offer the free times.'];
        }

        $confirmation = $this->confirmation('book_appointment', [
            'doctor_id' => $doctor->id,
            'service_id' => $service->id,
            'start_time' => $startAt->format('Y-m-d H:i'),
        ], [
            'service' => $service->name,
            'doctor' => $doctor->name,
            'start' => $startAt->format('Y-m-d H:i'),
            'weekday' => $startAt->locale('ar')->dayName,
            'price' => $price,
        ]);

        if ($confirmation !== null) {
            return $confirmation;
        }

        $appointment = $this->booking->book($patient, $doctor, $service, $startAt);

        $this->actions[] = ['type' => 'pay_appointment', 'appointment_id' => $appointment->id];

        return [
            'booked' => true,
            ...$this->describe($appointment->load(['doctor', 'service'])),
            'pay_within_minutes' => (int) config('beauty.booking_hold_minutes'),
            'next_step' => 'The patient must upload the payment receipt with the "ادفع الآن" button under this message before the hold runs out.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listMyAppointments(User $patient): array
    {
        $appointments = Appointment::query()
            ->with(['doctor', 'service'])
            ->where('patient_id', $patient->id)
            ->whereIn('status', AppointmentStatus::blocking())
            ->where('start_at', '>', now())
            ->occupyingSlot()
            ->orderBy('start_at')
            ->limit(10)
            ->get();

        return [
            'appointments' => $appointments->map(fn (Appointment $appointment): array => $this->describe($appointment))->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function rescheduleAppointment(User $patient, array $args): array
    {
        $appointment = $this->ownAppointment($patient, $args['appointment_id'] ?? null);

        if ($appointment === null || Gate::forUser($patient)->denies('reschedule', $appointment)) {
            return ['error' => 'No such appointment for this patient.'];
        }

        $startAt = $this->parseClinicTime($args['new_start_time'] ?? null);

        if ($startAt === null) {
            return ['error' => 'The new start time must be YYYY-MM-DD HH:MM.'];
        }

        if (($tooLate = $this->tooLateToChange($appointment)) !== null) {
            return $tooLate;
        }

        $confirmation = $this->confirmation('reschedule_appointment', [
            'appointment_id' => $appointment->id,
            'new_start_time' => $startAt->format('Y-m-d H:i'),
        ], [
            ...$this->describe($appointment->load(['doctor', 'service'])),
            'new_start' => $startAt->format('Y-m-d H:i'),
            'new_weekday' => $startAt->locale('ar')->dayName,
        ]);

        if ($confirmation !== null) {
            return $confirmation;
        }

        $moved = $this->booking->reschedule($appointment, $startAt);

        $this->actions[] = ['type' => 'view_appointments'];

        return ['moved' => true, ...$this->describe($moved->load(['doctor', 'service']))];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function cancelAppointment(User $patient, array $args): array
    {
        $appointment = $this->ownAppointment($patient, $args['appointment_id'] ?? null);

        if ($appointment === null || Gate::forUser($patient)->denies('cancel', $appointment)) {
            return ['error' => 'No such appointment for this patient.'];
        }

        if (($tooLate = $this->tooLateToChange($appointment)) !== null) {
            return $tooLate;
        }

        $confirmation = $this->confirmation(
            'cancel_appointment',
            ['appointment_id' => $appointment->id],
            $this->describe($appointment->load(['doctor', 'service'])),
        );

        if ($confirmation !== null) {
            return $confirmation;
        }

        $reason = is_string($args['reason'] ?? null) ? mb_substr(trim($args['reason']), 0, 500) : null;

        $cancelled = $this->cancellation->cancel($appointment, $reason ?: null);

        $this->actions[] = ['type' => 'view_appointments'];

        return [
            'cancelled' => true,
            'refund_due' => $cancelled->refund_required,
            'note' => $cancelled->refund_required ? 'The patient already paid; the clinic will contact them about the refund.' : null,
        ];
    }

    /**
     * Checked before asking, so the patient is not asked to confirm a change
     * the notice period will refuse anyway. The services check it again.
     *
     * @return array<string, string>|null
     */
    private function tooLateToChange(Appointment $appointment): ?array
    {
        $windowHours = (int) config('beauty.cancellation_window_hours');

        return $appointment->start_at->subHours($windowHours)->isPast()
            ? ['error' => "Appointments can only be changed at least {$windowHours} hours in advance; the patient can call the clinic."]
            : null;
    }

    /**
     * Null when this exact change was proposed in an earlier turn and may run
     * now; otherwise records it as the pending proposal and returns what the
     * model must show the patient.
     *
     * @param  array<string, mixed>  $key  what identifies the change
     * @param  array<string, mixed>  $details  what the patient is shown
     * @return array<string, mixed>|null
     */
    private function confirmation(string $function, array $key, array $details): ?array
    {
        $signature = $function.':'.json_encode($key);
        $pending = $this->conversation?->pending_action;

        $confirmed = $pending !== null
            && $pending['signature'] === $signature
            && $pending['turn'] < $this->turn
            && CarbonImmutable::parse($pending['proposed_at'])->addMinutes(self::PENDING_MINUTES)->isFuture();

        if ($confirmed) {
            $this->conversation->update(['pending_action' => null]);

            return null;
        }

        $this->conversation?->update(['pending_action' => [
            'signature' => $signature,
            'turn' => $this->turn,
            'proposed_at' => now()->toIso8601String(),
        ]]);

        return [
            'needs_confirmation' => true,
            'details' => $details,
            'instruction' => 'Nothing was changed yet. Show the patient these exact details and ask them to confirm. If they say yes in their next message, call '.$function.' again with the same arguments.',
        ];
    }

    /**
     * The doctor, service, duration and price of a bookable offering, or an
     * error in the first position.
     *
     * @param  array<string, mixed>  $args
     * @return array{0: User|array<string, string>, 1: ?Service, 2: ?int, 3: ?string}
     */
    private function offering(array $args): array
    {
        $doctor = User::find((int) ($args['doctor_id'] ?? 0));

        if ($doctor === null || ! $doctor->isBookableDoctor()) {
            return [['error' => 'No bookable doctor with that id.'], null, null, null];
        }

        $service = $doctor->offeredServices()
            ->wherePivot('service_id', (int) ($args['service_id'] ?? 0))
            ->wherePivot('is_active', true)
            ->first();

        if ($service === null) {
            return [['error' => 'This doctor does not offer that service.'], null, null, null];
        }

        return [$doctor, $service, (int) $service->pivot->duration_minutes, $service->pivot->price];
    }

    /**
     * Clinic times (HH:MM) a visit of this length can start at.
     *
     * @param  array<int, array{start_at: CarbonImmutable, end_at: CarbonImmutable, available: bool}>  $slots
     * @return array<int, string>
     */
    private function freeStartTimes(array $slots, int $duration): array
    {
        $timezone = config('beauty.clinic_timezone');
        $times = [];

        foreach ($slots as $index => $slot) {
            if ($this->fits($slots, $index, $duration)) {
                $times[] = $slot['start_at']->timezone($timezone)->format('H:i');
            }
        }

        return $times;
    }

    /**
     * Whether a visit of this length fits from slot $index: every slot it
     * covers is free and they follow each other with no gap.
     *
     * @param  array<int, array{start_at: CarbonImmutable, end_at: CarbonImmutable, available: bool}>  $slots
     */
    private function fits(array $slots, int $index, int $duration): bool
    {
        $end = $slots[$index]['start_at']->addMinutes($duration);
        $reached = $slots[$index]['start_at'];

        for ($i = $index; $i < count($slots) && $slots[$i]['start_at']->lessThan($end); $i++) {
            if (! $slots[$i]['available'] || ! $slots[$i]['start_at']->equalTo($reached)) {
                return false;
            }

            $reached = $slots[$i]['end_at'];
        }

        return $reached->greaterThanOrEqualTo($end);
    }

    private function ownAppointment(User $patient, mixed $id): ?Appointment
    {
        return Appointment::query()
            ->where('patient_id', $patient->id)
            ->find((int) $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Appointment $appointment): array
    {
        $timezone = config('beauty.clinic_timezone');
        $start = $appointment->start_at->timezone($timezone);
        $windowHours = (int) config('beauty.cancellation_window_hours');
        $changeable = $start->subHours($windowHours)->isFuture();

        return [
            'appointment_id' => $appointment->id,
            'service' => $appointment->service?->name,
            'doctor' => $appointment->doctor?->name,
            'start' => $start->format('Y-m-d H:i'),
            'weekday' => $start->locale('ar')->dayName,
            'price' => $appointment->price,
            'status' => $appointment->status->value,
            'can_cancel' => $changeable,
            'moves_left' => $changeable
                ? max(0, (int) config('beauty.max_reschedules_per_appointment') - $appointment->reschedule_count)
                : 0,
        ];
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, config('beauty.clinic_timezone')) ?: null;
    }

    private function parseClinicTime(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', trim($value))) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d H:i', trim($value), config('beauty.clinic_timezone')) ?: null;
    }
}
