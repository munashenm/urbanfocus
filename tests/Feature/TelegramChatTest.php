<?php

namespace Tests\Feature;

use App\Mail\ChatHandoverAlert;
use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TelegramChatTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'telegram-test-secret-not-for-production';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'Africa/Johannesburg'));
        Mail::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_alert_reply_and_follow_up_stay_in_the_correct_website_conversation(): void
    {
        $agent = $this->enableTelegram();
        $alertId = 300;
        Http::fake(['https://api.telegram.org/*' => function () use (&$alertId) {
            return Http::response(['ok' => true, 'result' => ['message_id' => ++$alertId]]);
        }]);

        $this->postJson(route('chat.messages'), ['body' => 'I need to talk to a person.'])->assertOk();
        $first = ChatConversation::query()->sole();
        Mail::assertSent(ChatHandoverAlert::class);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === '12345'
            && str_contains($request['text'], 'I need to talk to a person.'));

        $this->withSession(['chat_public_token' => null])->postJson(route('chat.handover'), [])->assertOk();
        $second = ChatConversation::query()->whereKeyNot($first->id)->sole();
        $this->postReply(401, 301)->assertOk()->assertJsonPath('method', 'sendMessage');
        $this->postReply(401, 301)->assertOk()->assertJsonMissingPath('method');

        $this->assertSame($agent->id, $first->fresh()->assigned_user_id);
        $this->assertSame(1, $first->messages()->where('sender', 'staff')->count());
        $this->assertSame(0, $second->messages()->where('sender', 'staff')->count());
        $this->getJson(route('chat.session'))->assertOk()->assertDontSee('I can help with that.');

        $this->withSession(['chat_public_token' => $first->public_token])
            ->getJson(route('chat.session'))->assertOk()->assertSee('I can help with that.');
        $this->postJson(route('chat.messages'), ['body' => 'Here is my follow-up.'])->assertOk();
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Here is my follow-up.'));
    }

    public function test_webhook_rejects_disabled_configuration_wrong_secret_and_unlinked_replies(): void
    {
        $this->postReply(401, 301)->assertNotFound();
        $this->enableTelegram();
        $this->postReply(401, 301, secret: 'wrong')->assertNotFound();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 301]])]);
        $this->postJson(route('chat.handover'), [])->assertOk();
        $conversation = ChatConversation::query()->sole();

        $this->postReply(401, 301, senderId: 54321)->assertOk()->assertJsonMissingPath('method');
        $this->postReply(401, 999)->assertOk()->assertJsonMissingPath('method');
        $conversation->update(['status' => 'closed']);
        $this->postReply(401, 301)->assertOk()->assertJsonPath('method', 'sendMessage');
        $this->assertSame(0, $conversation->messages()->where('sender', 'staff')->count());
    }

    public function test_telegram_failure_preserves_the_handoff_and_email_alert(): void
    {
        $this->enableTelegram();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 503)]);

        $this->postJson(route('chat.handover'), [])->assertOk();

        $this->assertSame('waiting_staff', ChatConversation::query()->sole()->status);
        $this->assertDatabaseEmpty('chat_telegram_messages');
        Mail::assertSent(ChatHandoverAlert::class);
    }

    private function enableTelegram(): User
    {
        $agent = User::factory()->create(['is_admin' => true, 'is_active' => true]);
        $agent->syncRoles(['chat_agent']);
        config([
            'chat.telegram.enabled' => true,
            'chat.telegram.bot_token' => '123:fake-token',
            'chat.telegram.webhook_secret' => self::SECRET,
            'chat.telegram.user_id' => '12345',
            'chat.telegram.agent_email' => $agent->email,
        ]);

        return $agent;
    }

    private function postReply(int $messageId, int $replyTo, int $senderId = 12345, string $secret = self::SECRET)
    {
        return $this->postJson(route('chat.telegram.webhook'), ['message' => [
            'message_id' => $messageId,
            'chat' => ['type' => 'private', 'id' => 12345],
            'from' => ['id' => $senderId, 'is_bot' => false],
            'reply_to_message' => ['message_id' => $replyTo],
            'text' => 'I can help with that.',
        ]], ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
    }
}
