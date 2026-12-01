<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The chat fields the app exports with every message: reply, edit, "delete for everyone" and @everyone. */
    public function up(): void
    {
        Schema::table('task_notes', function (Blueprint $table) {
            $table->foreignId('reply_to_id')
                ->nullable()
                ->after('actor_type')
                ->constrained('task_notes')
                ->nullOnDelete();
            $table->timestamp('edited_at')->nullable()->after('reply_to_id');
            $table->boolean('mentions_all')->default(false)->after('edited_at');
            $table->foreignId('deleted_by')
                ->nullable()
                ->after('mentions_all')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('task_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reply_to_id');
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropColumn(['edited_at', 'mentions_all']);
        });
    }
};
