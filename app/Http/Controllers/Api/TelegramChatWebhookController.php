<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatConversation;
use App\Services\Chat\ChatLiveService;
use App\Services\Chat\TelegramChatChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TelegramChatWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramChatChannel $telegram, ChatLiveService $live): JsonResponse
    {
        if (! $telegram->enabled() || ! hash_equals(
            (string) config('chat.telegram.webhook_secret'),
            (string) $request->header('X-Telegram-Bot-Api-Secret-Token'),
        )) {
            abort(404);
        }

        $userId = (string) config('chat.telegram.user_id');
        $message = $request->input('message');
        if (data_get($message, 'chat.type') !== 'private'
            || (string) data_get($message, 'chat.id') !== $userId
            || (string) data_get($message, 'from.id') !== $userId
            || data_get($message, 'from.is_bot') !== false) {
            return response()->json(['ok' => true]);
        }

        $messageId = data_get($message, 'message_id');
        $replyTo = data_get($message, 'reply_to_message.message_id');
        $text = data_get($message, 'text');
        if (! is_int($messageId) || $messageId < 1 || ! is_int($replyTo) || $replyTo < 1
            || ! is_string($text) || trim(strip_tags($text)) === '' || mb_strlen($text) > 5000) {
            return response()->json(['ok' => true]);
        }

        $agent = $telegram->agent();
        if (! $agent) {
            return response()->json(['ok' => true]);
        }

        $result = DB::transaction(function () use ($telegram, $live, $agent, $messageId, $replyTo, $text): ?string {
            $alert = DB::table('chat_telegram_messages')->where($telegram->messageKey($replyTo))
                ->whereNotNull('visitor_message_id')->first();
            if (! $alert) {
                return null;
            }

            $conversation = ChatConversation::query()->lockForUpdate()->find($alert->conversation_id);
            if (! $conversation || ! in_array($conversation->status, ['waiting_staff', 'live'], true)
                || ($conversation->status === 'live' && (int) $conversation->assigned_user_id !== $agent->id)) {
                return 'This chat is no longer available to answer from Telegram. Check the Urban Focus staff inbox.';
            }

            $accepted = DB::table('chat_telegram_messages')->insertOrIgnore($telegram->messageKey($messageId) + [
                'conversation_id' => $conversation->id,
            ]);
            if (! $accepted) {
                return null;
            }

            if ($conversation->status === 'waiting_staff') {
                $conversation = $live->claim($conversation, $agent);
            }
            $live->reply($conversation, $agent, $text);

            return "Reply posted to Urban Focus website chat #{$conversation->id}.";
        });

        return response()->json($result === null ? ['ok' => true] : [
            'method' => 'sendMessage',
            'chat_id' => $userId,
            'text' => $result,
            'reply_parameters' => ['message_id' => $messageId],
        ]);
    }
}
