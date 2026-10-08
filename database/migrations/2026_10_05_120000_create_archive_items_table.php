<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Archive of everything that was closed or deleted, in the web portal and in the mobile app
     * (tasks, articles, announcements, info pages, links, header icons, admins...).
     * App items are imported manually (once a month) from a JSON export of the app.
     * The archive is a read-only record: items are never restored or permanently deleted from it.
     */
    public function up(): void
    {
        Schema::create('archive_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('source', 20)->default('web');          // web | app
            $table->string('type', 40);                            // task | post | announcement | info | website | header_icon | admin | category | user
            $table->string('reason', 20)->default('deleted');      // deleted | closed
            $table->string('original_uuid')->nullable();           // id of the item in its own system
            $table->string('title');
            $table->text('description')->nullable();
            $table->json('payload')->nullable();                   // full snapshot of the item at the time it was archived
            $table->string('performed_by_name')->nullable();
            $table->string('performed_by_personal_number')->nullable();
            $table->timestamp('archived_at')->useCurrent();
            $table->timestamp('imported_at')->nullable();          // set for items imported from the app export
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
