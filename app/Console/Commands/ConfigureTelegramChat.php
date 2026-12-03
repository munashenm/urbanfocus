<?php

namespace App\Console\Commands;

use App\Services\Chat\TelegramChatChannel;
use Illuminate\Console\Command;
use Throwable;

class ConfigureTelegramChat extends Command
{
    protected $signature = 'chat:telegram {--discover : List private Telegram user IDs after starting the bot}';

    protected $description = 'Discover the support bot owner or register the Urban Focus Telegram webhook';

    public function handle(TelegramChatChannel $telegram): int
    {
        try {
            if ($this->option('discover')) {
                $updates = $telegram->request('getUpdates', ['allowed_updates' => ['message']]);
                $ids = collect($updates)
                    ->pluck('message')
                    ->filter(fn ($message) => data_get($message, 'chat.type') === 'private'
                        && data_get($message, 'from.is_bot') === false
                        && data_get($message, 'chat.id') === data_get($message, 'from.id'))
                    ->pluck('from.id')->filter()->unique();

                if ($ids->isEmpty()) {
                    $this->error('No private sender found. Open the dedicated bot in Telegram and tap Start.');

                    return self::FAILURE;
                }

                foreach ($ids as $id) {
                    $this->line((string) $id);
                }

                return self::SUCCESS;
            }

            $url = route('chat.telegram.webhook');
            if (! $telegram->enabled() || ! $telegram->agent() || ! str_starts_with($url, 'https://')) {
                $this->error('Configure Telegram, an active chat agent, and an HTTPS APP_URL before registration.');

                return self::FAILURE;
            }

            $telegram->request('setWebhook', [
                'url' => $url,
                'secret_token' => (string) config('chat.telegram.webhook_secret'),
                'allowed_updates' => ['message'],
            ]);
            $this->info("Telegram webhook registered at {$url}.");

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Telegram setup failed. Check the dedicated bot token, connection and existing webhook settings.');

            return self::FAILURE;
        }
    }
}
