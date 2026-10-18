<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_note_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->timestamps();

            $table->unique(['task_note_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_note_reads');
    }
};
