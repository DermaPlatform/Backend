<?php

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Stage 1 of the assistant: answering questions from the live catalog.
 * The AI service is faked; no test reaches the real API.
 */
beforeEach(function (): void {
    Http::preventStrayRequests();

    $this->patient = User::factory()->patient()->create(['name' => 'سارة المصري', 'phone' => '0599111222']);

    $category = ServiceCategory::factory()->create(['name' => 'الحقن التجميلية']);
    $this->service = Service::factory()->for($category, 'category')->create([
        'name' => 'بوتوكس لخطوط التعبير',
        'is_active' => true,
    ]);

    $this->doctor = User::factory()->doctor()->create(['name' => 'د. رنا خليل']);
    $this->doctor->offeredServices()->attach($this->service->id, [
        'price' => 320,
        'duration_minutes' => 30,
        'is_active' => true,
    ]);
});

function geminiReplies(string ...$texts): void
{
    $sequence = Http::sequence();

    foreach ($texts as $text) {
        $sequence->push(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]]);
    }

    Http::fake(['generativelanguage.googleapis.com/*' => $sequence]);
}

function askAssistant(string $message): TestResponse
{
    return test()->actingAsPortal(test()->patient)
        ->postJson(route('api.v1.assistant.messages.store'), ['message' => $message]);
}

it('answers a question and keeps both turns', function (): void {
    geminiReplies('سعر البوتوكس يبدأ من 320 ₪.');

    askAssistant('كم سعر البوتوكس؟')
        ->assertCreated()
        ->assertJsonPath('data.role', 'assistant')
        ->assertJsonPath('data.content', 'سعر البوتوكس يبدأ من 320 ₪.');

    $this->getJson(route('api.v1.assistant.messages.index'))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.role', 'user')
        ->assertJsonPath('data.0.content', 'كم سعر البوتوكس؟')
        ->assertJsonPath('data.1.role', 'assistant');
});

it('gives the model the live catalog, the rules and the safety instructions', function (): void {
    geminiReplies('تمام');

    askAssistant('ما الخدمات المتوفرة؟')->assertCreated();

    Http::assertSent(function (Request $request): bool {
        $system = $request['systemInstruction']['parts'][0]['text'];

        return str_contains($request->url(), ':generateContent')
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && str_contains($system, 'بوتوكس لخطوط التعبير')
            && str_contains($system, '320 ₪')
            && str_contains($system, 'د. رنا خليل')
            && str_contains($system, 'Do not diagnose')
            && str_contains($system, '24 hours before');
    });
});

it('never sends the patient\'s name or phone to the AI service', function (): void {
    geminiReplies('أهلاً');

    askAssistant('مرحبا')->assertCreated();

    Http::assertSent(function (Request $request): bool {
        $body = json_encode($request->data(), JSON_UNESCAPED_UNICODE);

        return ! str_contains($body, 'سارة المصري') && ! str_contains($body, '0599111222');
    });
});

it('leaves out services nobody can book and inactive doctors', function (): void {
    Service::factory()->create(['name' => 'خدمة بلا أطباء', 'is_active' => true]);
    User::factory()->doctor()->create(['name' => 'د. معطّل', 'is_active' => false]);
    geminiReplies('تمام');

    askAssistant('ما الخدمات؟')->assertCreated();

    Http::assertSent(fn (Request $request): bool => ! str_contains($request['systemInstruction']['parts'][0]['text'], 'خدمة بلا أطباء')
        && ! str_contains($request['systemInstruction']['parts'][0]['text'], 'د. معطّل'));
});

it('sends earlier turns so a follow-up question makes sense', function (): void {
    geminiReplies('البوتوكس يبدأ من 320 ₪.', 'الجلسة 30 دقيقة.');

    askAssistant('كم سعر البوتوكس؟')->assertCreated();
    askAssistant('وكم مدتها؟')->assertCreated();

    $last = Http::recorded()->last()[0];

    expect($last['contents'])->toHaveCount(3)
        ->and($last['contents'][0]['role'])->toBe('user')
        ->and($last['contents'][1]['role'])->toBe('model')
        ->and($last['contents'][2]['parts'][0]['text'])->toBe('وكم مدتها؟');
});

it('starts a fresh conversation on reset', function (): void {
    geminiReplies('أهلاً');
    askAssistant('مرحبا')->assertCreated();

    $this->postJson(route('api.v1.assistant.reset'))->assertOk();

    $this->getJson(route('api.v1.assistant.messages.index'))->assertJsonCount(0, 'data');
    expect(AssistantConversation::where('user_id', $this->patient->id)->count())->toBe(2);
});

it('stores nothing and answers 503 when the AI service fails', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'quota']], 429)]);

    askAssistant('مرحبا')->assertStatus(503);

    expect(AssistantMessage::count())->toBe(0);
});

it('answers 503 when the model returns no text, for example a blocked reply', function (): void {
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
        'promptFeedback' => ['blockReason' => 'SAFETY'],
    ])]);

    askAssistant('مرحبا')->assertStatus(503);
});

it('answers 503 when no API key is configured, without calling out', function (): void {
    config(['beauty.assistant.api_key' => null]);
    Http::fake();

    askAssistant('مرحبا')->assertStatus(503);

    Http::assertNothingSent();
});

it('caps how many messages one patient sends a day', function (): void {
    config(['beauty.assistant.daily_messages_per_user' => 2]);
    geminiReplies('1', '2', '3');

    askAssistant('أ')->assertCreated();
    askAssistant('ب')->assertCreated();
    askAssistant('ج')->assertUnprocessable()->assertJsonValidationErrors('message');

    Http::assertSentCount(2);
});

it('validates the message', function (): void {
    Http::fake();
    $this->actingAsPortal($this->patient);

    $this->postJson(route('api.v1.assistant.messages.store'), ['message' => '   '])
        ->assertJsonValidationErrors('message');
    $this->postJson(route('api.v1.assistant.messages.store'), ['message' => str_repeat('أ', 1001)])
        ->assertJsonValidationErrors('message');

    Http::assertNothingSent();
});

it('keeps each patient\'s conversation private', function (): void {
    geminiReplies('أهلاً');
    askAssistant('سؤالي الخاص')->assertCreated();

    $this->actingAsPortal(User::factory()->patient()->create())
        ->getJson(route('api.v1.assistant.messages.index'))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('is for patients only', function (): void {
    Http::fake();

    $this->postJson(route('api.v1.assistant.messages.store'), ['message' => 'x'])->assertUnauthorized();

    $this->actingAsPortal($this->doctor)
        ->postJson(route('api.v1.assistant.messages.store'), ['message' => 'x'])
        ->assertForbidden();

    Http::assertNothingSent();
});
