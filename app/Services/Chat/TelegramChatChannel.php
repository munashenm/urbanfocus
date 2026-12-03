<?php

namespace App\Services\Chat;

use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TelegramChatChannel
{
    public function enabled(): bool
    {
        return config('chat.enabled')
            && config('chat.telegram.enabled')
            && preg_match('/^[1-9][0-9]*:[A-Za-z0-9_-]+$/D', (string) config('chat.telegram.bot_token')) === 1
            && preg_match('/^[A-Za-z0-9_-]{32,256}$/D', (string) config('chat.telegram.webhook_secret')) === 1
            && preg_match('/^[1-9][0-9]{0,15}$/D', (string) config('chat.telegram.user_id')) === 1
            && filled(config('chat.telegram.agent_email'));
    }

    public function agent(): ?User
    {
        $agent = User::query()
            ->where('email', config('chat.telegram.agent_email'))
            ->where('is_active', true)
            ->first();

        return $agent?->hasPermission('chat.agent') ? $agent : null;
    }

    public function messageKey(int $messageId): array
    {
        return [
            'bot_id' => Str::before((string) config('chat.telegram.bot_token'), ':'),
            'telegram_user_id' => (string) config('chat.telegram.user_id'),
            'telegram_message_id' => $messageId,
        ];
    }

    public function notifyQueued(ChatConversation $conversation): void
    {
        if (! $this->enabled() || $conversation->status !== 'waiting_staff') {
            return;
        }

        $message = $conversation->messages()->where('sender', 'visitor')->latest('id')->first();
        if ($message) {
            $this->notifyCustomerMessage($conversation, $message);
        }
    }

    public function notifyCustomerMessage(ChatConversation $conversation, ChatMessage $message): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $agent = $this->agent();
            if (! $agent || ($conversation->assigned_user_id && (int) $conversation->assigned_user_id !== $agent->id)) {
                return;
            }

            $scope = $this->messageKey(0);
            unset($scope['telegram_message_id']);
            if (DB::table('chat_telegram_messages')->where($scope)->where('conversation_id', $conversation->id)
                ->where('visitor_message_id', $message->id)->exists()) {
                return;
            }

            $preview = in_array($message->kind, ['message', 'handover'], true)
                ? Str::limit($message->body, 800)
                : 'Open the staff inbox for the request details.';
            $result = $this->request('sendMessage', [
                'chat_id' => (string) config('chat.telegram.user_id'),
                'text' => "Urban Focus website chat #{$conversation->id}\n\n{$preview}\n\n"
                    ."Use Reply on this alert to answer on the website.\n".route('admin.live-chat.index'),
                'protect_content' => true,
                'link_preview_options' => ['is_disabled' => true],
            ]);

            $messageId = data_get($result, 'message_id');
            if (! is_int($messageId) || $messageId < 1) {
                throw new RuntimeException('Telegram did not return a message ID.');
            }

            DB::table('chat_telegram_messages')->insert($this->messageKey($messageId) + [
                'conversation_id' => $conversation->id,
                'visitor_message_id' => $message->id,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Telegram chat alert could not be sent', [
                'conversation_id' => $conversation->id,
                'exception_type' => $exception::class,
            ]);
        }
    }

    public function request(string $method, array $payload): mixed
    {
        $token = (string) config('chat.telegram.bot_token');
        if (! preg_match('/^[1-9][0-9]*:[A-Za-z0-9_-]+$/D', $token)) {
            throw new RuntimeException('Telegram bot token is missing or invalid.');
        }

        $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(4)
            ->post("https://api.telegram.org/bot{$token}/{$method}", $payload);
        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the Bot API request.');
        }

        return $response->json('result');
    }
}
