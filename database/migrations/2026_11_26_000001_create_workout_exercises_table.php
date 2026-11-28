<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workout_exercises', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // Open list of affected muscles, e.g. ["biceps","triceps"]
            $table->json('muscles')->nullable();
            // Ordered S3 paths; array position is the display order
            $table->json('photos')->nullable();
            $table->timestamps();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_exercises');
    }
};
