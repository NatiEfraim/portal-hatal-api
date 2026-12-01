<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Emoji reactions to a task or ticket message; the emoji is kept as it arrives, e.g. "[לב]" (see ChatEmojiEnum). */
    public function up(): void
    {
        Schema::create('chat_reactions', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->morphs('reactable');
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('emoji');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_reactions');
    }
};
