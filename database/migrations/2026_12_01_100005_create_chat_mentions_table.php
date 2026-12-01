<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The users mentioned (@name) in a task or ticket message. */
    public function up(): void
    {
        Schema::create('chat_mentions', function (Blueprint $table) {
            $table->id();
            $table->morphs('mentionable');
            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['mentionable_type', 'mentionable_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_mentions');
    }
};
