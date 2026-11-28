<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workout_entries', function (Blueprint $table): void {
            $table->enum('weight_unit', ['kg', 'lb'])->default('kg')->after('weight');
        });
    }

    public function down(): void
    {
        Schema::table('workout_entries', function (Blueprint $table): void {
            $table->dropColumn('weight_unit');
        });
    }
};
