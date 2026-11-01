<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Adds personal_id (ID number), the identifier the mobile app uses for users. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('personal_id')->nullable()->unique()->after('personal_number');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['personal_id']);
            $table->dropColumn('personal_id');
        });
    }
};
