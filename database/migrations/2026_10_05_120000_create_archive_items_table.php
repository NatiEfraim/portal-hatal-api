<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Read-only archive of everything closed or deleted, in the web portal and in the mobile app. */
    public function up(): void
    {
        Schema::create('archive_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('source', 20)->default('web');
            $table->string('type', 40);
            $table->string('reason', 20)->default('deleted');
            $table->string('original_uuid')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            $table->json('payload')->nullable();
            $table->string('performed_by_name')->nullable();
            $table->string('performed_by_personal_number')->nullable();
            $table->timestamp('archived_at')->useCurrent();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'reason']);
            $table->index('archived_at');
            $table->index(['type', 'original_uuid', 'reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archive_items');
    }
};
