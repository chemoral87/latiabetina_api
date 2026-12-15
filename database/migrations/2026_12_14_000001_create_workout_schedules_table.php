<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workout_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workout_exercise_id')->constrained('workout_exercises')->cascadeOnDelete();
            // Repeat the exercise every N days; one schedule per user + exercise
            $table->unsignedInteger('interval_days');
            $table->timestamps();

            $table->unique(['user_id', 'workout_exercise_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workout_schedules');
    }
};
