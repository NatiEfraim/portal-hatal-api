<?php

use App\Enums\FileTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('files', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->morphs('fileable');
            $table->string('disk')->default('public');
            $table->string('path');
            $table->string('name');
            $table->string('mime_type')->nullable();
            $table->string('type')->default(FileTypeEnum::TASK_NOTE_FILE->value);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('files');
    }
};
