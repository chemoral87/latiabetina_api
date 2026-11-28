<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workout_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workout_id')->constrained('workouts')->cascadeOnDelete();
            // Keep the logged set even if the catalog exercise is later removed
            $table->foreignId('workout_exercise_id')->nullable()->constrained('workout_exercises')->nullOnDelete();
            $table->decimal('weight', 8, 2)->nullable();
            $table->unsignedInteger('reps')->nullable();
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_entries');
    }
};
