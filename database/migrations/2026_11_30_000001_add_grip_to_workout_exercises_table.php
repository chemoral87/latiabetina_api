<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workout_exercises', function (Blueprint $table): void {
            // Grip position: prono (palms down), neutral, supino (palms up)
            $table->string('grip', 20)->nullable()->after('muscles');
        });
    }

    public function down(): void
    {
        Schema::table('workout_exercises', function (Blueprint $table): void {
            $table->dropColumn('grip');
        });
    }
};