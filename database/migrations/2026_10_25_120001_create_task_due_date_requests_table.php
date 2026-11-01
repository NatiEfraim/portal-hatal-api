<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Due date requests of a task; they point to users, not task_assignees rows, because an import replaces the assignees. */
    public function up(): void
    {
        Schema::create('task_due_date_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('requested_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->foreignId('reviewed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('status')->default('pending_approval');
            $table->dateTime('original_due_at');
            $table->dateTime('requested_due_at');
            $table->text('note')->nullable();
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->index(['task_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_due_date_requests');
    }
};
