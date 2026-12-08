<?php

namespace App\Services\Assistant;

use App\Exceptions\AssistantUnavailableException;
use App\Exceptions\BookingNotAllowedException;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The patient's chat assistant: answers questions from the live catalog and
 * books, moves and cancels appointments for the patient through AssistantTools.
 *
 * Nothing that identifies the patient goes to the model: no name, phone or
 * medical record. Tool results carry only the patient's own appointments.
 */
class AssistantService
{
    /**
     * Function-call rounds allowed for one question. A booking takes three at
     * most (availability, book, then the answer); the cap stops a confused
     * model from looping on the free quota.
     */
    private const MAX_ROUNDS = 6;

    public function __construct(
        private readonly GeminiClient $client,
        private readonly ClinicKnowledge $knowledge,
        private readonly AssistantTools $tools,
    ) {}

    /**
     * Answer the patient, acting for them when asked, and keep both turns.
     *
     * When the model fails before doing anything, nothing is stored and the
     * patient can simply ask again. When it fails after a tool already changed
     * something, the change stands, so a plain confirmation is stored instead
     * of losing it.
     *
     * @throws BookingNotAllowedException when the patient used up today's messages
     * @throws AssistantUnavailableException when the model gives no answer and nothing was done
     */
    public function reply(User $patient, string $question): AssistantMessage
    {
        $this->assertDailyAllowance($patient);

        $conversation = $this->conversationFor($patient);

        $contents = [
            ...$this->history($conversation),
            ['role' => 'user', 'parts' => [['text' => $question]]],
        ];

        $this->tools->beginTurn($conversation);

        try {
            $answer = $this->converse($patient, $contents);
        } catch (AssistantUnavailableException $exception) {
            $actions = $this->tools->takeActions();

            if ($actions === []) {
                throw $exception;
            }

            return $this->store($conversation, $question, 'تم تنفيذ طلبك. تجدون التفاصيل في صفحة «مواعيدي».', $actions);
        }

        return $this->store($conversation, $question, $answer, $this->tools->takeActions());
    }

    /**
     * The patient's running conversation, or a new one.
     */
    public function conversationFor(User $patient): AssistantConversation
    {
        return AssistantConversation::query()
            ->where('user_id', $patient->id)
            ->latest('updated_at')
            ->latest('id')
            ->first() ?? AssistantConversation::create(['user_id' => $patient->id]);
    }

    /**
     * Start over: the next question opens a fresh conversation.
     */
    public function startOver(User $patient): AssistantConversation
    {
        return AssistantConversation::create(['user_id' => $patient->id]);
    }

    /**
     * Ask the model, run the functions it calls, and repeat until it answers
     * in text.
     *
     * The model's content goes back exactly as it came, since newer Gemini
     * models attach signatures to their function calls and reject a turn
     * whose call was rebuilt.
     *
     * @param  array<int, array<string, mixed>>  $contents
     *
     * @throws AssistantUnavailableException
     */
    private function converse(User $patient, array $contents): string
    {
        $systemPrompt = $this->systemPrompt();
        $functions = $this->tools->declarations();

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $content = $this->client->generate($systemPrompt, $contents, $functions);

            $calls = array_values(array_filter(
                $content['parts'],
                fn (array $part): bool => isset($part['functionCall']['name']),
            ));

            if ($calls === []) {
                $text = trim(collect($content['parts'])->pluck('text')->filter()->implode(''));

                if ($text === '') {
                    throw new AssistantUnavailableException('The assistant could not answer that.');
                }

                return $text;
            }

            $contents[] = $content;
            $contents[] = [
                'role' => 'user',
                'parts' => array_map(fn (array $part): array => $this->runCall($patient, $part['functionCall']), $calls),
            ];
        }

        Log::warning('Assistant hit the function-call round limit.', ['patient_id' => $patient->id]);

        throw new AssistantUnavailableException('The assistant could not finish that.');
    }

    /**
     * @param  array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function runCall(User $patient, array $call): array
    {
        $args = is_array($call['args'] ?? null) ? $call['args'] : (array) ($call['args'] ?? []);

        $response = [
            'name' => $call['name'],
            'response' => $this->tools->run($patient, $call['name'], $args),
        ];

        if (isset($call['id'])) {
            $response['id'] = $call['id'];
        }

        return ['functionResponse' => $response];
    }

    /**
     * The last few turns as Gemini contents. Only the visible text is kept
     * between questions; what a function returned lives on in the reply that
     * used it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function history(AssistantConversation $conversation): array
    {
        return $conversation->messages()
            ->latest('id')
            ->limit((int) config('beauty.assistant.history_messages'))
            ->get()
            ->reverse()
            ->map(fn (AssistantMessage $message): array => [
                'role' => $message->role === AssistantMessage::ROLE_ASSISTANT ? 'model' : 'user',
                'parts' => [['text' => $message->content]],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $actions
     */
    private function store(AssistantConversation $conversation, string $question, string $answer, array $actions): AssistantMessage
    {
        return DB::transaction(function () use ($conversation, $question, $answer, $actions): AssistantMessage {
            $conversation->messages()->create(['role' => AssistantMessage::ROLE_USER, 'content' => $question]);
            $reply = $conversation->messages()->create([
                'role' => AssistantMessage::ROLE_ASSISTANT,
                'content' => $answer,
                'actions' => $actions === [] ? null : $actions,
            ]);
            $conversation->touch();

            return $reply;
        });
    }

    /**
     * The free tier has a shared daily quota, so one account cannot spend it
     * for everyone else.
     *
     * @throws BookingNotAllowedException
     */
    private function assertDailyAllowance(User $patient): void
    {
        $limit = (int) config('beauty.assistant.daily_messages_per_user');

        $sentToday = AssistantMessage::query()
            ->where('role', AssistantMessage::ROLE_USER)
            ->where('created_at', '>=', now(config('beauty.clinic_timezone'))->startOfDay()->utc())
            ->whereHas('conversation', fn ($query) => $query->where('user_id', $patient->id))
            ->count();

        if ($sentToday >= $limit) {
            throw new BookingNotAllowedException(
                "You have reached today's limit of {$limit} messages. Please try again tomorrow.",
                'message',
            );
        }
    }

    private function systemPrompt(): string
    {
        $now = CarbonImmutable::now(config('beauty.clinic_timezone'))->locale('ar');
        $today = $now->format('Y-m-d').' ('.$now->dayName.'), '.$now->format('H:i');
        $windowHours = (int) config('beauty.cancellation_window_hours');

        return <<<PROMPT
        You are the assistant of Beauty (بيوتي), a platform for cosmetic and dermatology clinics in Gaza.
        Patients chat with you inside the platform to learn about services, prices, doctors and opening hours, and to book, move or cancel their appointments.
        Now, clinic time: {$today}. Resolve words like "tomorrow" or "next Sunday" from this date.

        How to answer:
        - Reply in the language of the patient's latest message (English question, English answer), even if earlier turns were in Arabic. Default to clear, friendly Arabic. Keep answers short: a few sentences or a short list.
        - You do not know whether the patient is a man or a woman. In Arabic, address them with the plural form (يمكنكم، تواصلوا) rather than a gendered singular.
        - Use only the facts below and what your functions return. Prices are in shekels (₪) and differ per doctor. If something is not covered, say you don't know and give the clinic phone number. Never invent services, prices, doctors, times, discounts or policies.
        - Never write URLs or paths. Buttons for the next step appear under your message on their own.
        - Never show internal ids to the patient.

        Booking, moving and cancelling:
        - To book: find the service, and the doctor if several offer it (ask the patient to choose). Ask for the day if they did not say. Call check_availability and offer only the times it returns; if the day is full or closed, suggest checking another day.
        - Only book a time the patient picked themselves. Never pick one for them, not even the first free time.
        - book_appointment, reschedule_appointment and cancel_appointment work in two steps. The first call changes nothing and returns needs_confirmation with the details: show those exact details (service, doctor, day, time, price) and ask the patient to confirm. When the patient says yes in their next message, call the same function again with the same arguments; that call makes the change. If they change anything, the new details need their own confirmation.
        - Never say something was booked, moved or cancelled unless the function returned booked, moved or cancelled.
        - After booking, tell them the time is held for a limited time and they must upload the payment receipt with the "ادفع الآن" button under your message, or the booking lapses.
        - To move or cancel, call list_my_appointments to find the appointment; never ask the patient for an id. Appointments can be changed only up to {$windowHours} hours before they start.
        - If a function returns an error, explain it simply and suggest what to do instead.

        Safety:
        - You are not a doctor. Do not diagnose, interpret symptoms or photos, or recommend a treatment, product or dose for anyone's condition. Say kindly that this needs a doctor, and suggest booking a consultation (in person or online).
        - For anything that sounds urgent (severe pain, swelling, bleeding, allergic reaction, breathing trouble), tell the patient to seek emergency care or call the clinic right away.
        - Do not ask for personal or medical details, and tell the patient not to share them in this chat.

        Facts:
        {$this->knowledge->asText()}
        PROMPT;
    }
}
