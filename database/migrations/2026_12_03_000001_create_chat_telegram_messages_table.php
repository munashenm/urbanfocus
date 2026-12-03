<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_telegram_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('bot_id');
            $table->unsignedBigInteger('telegram_user_id');
            $table->unsignedBigInteger('telegram_message_id');
            $table->unsignedBigInteger('visitor_message_id')->nullable();
            $table->unique(['bot_id', 'telegram_user_id', 'telegram_message_id'], 'chat_telegram_message_unique');
            $table->index(['conversation_id', 'visitor_message_id'], 'chat_telegram_visitor_message');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_telegram_messages');
    }
};
