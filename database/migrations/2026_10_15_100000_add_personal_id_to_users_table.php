<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // the mobile app identifies users by personal_id (ID number), not personal_number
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
