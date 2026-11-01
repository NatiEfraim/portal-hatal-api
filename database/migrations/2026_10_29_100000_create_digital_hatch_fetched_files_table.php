<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Names of the FTP files already read, so they are not read again. */
    public function up(): void
    {
        Schema::create('digital_hatch_fetched_files', function (Blueprint $table) {
            $table->id();
            $table->uuid();
            $table->string('file_name')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('digital_hatch_fetched_files');
    }
};
