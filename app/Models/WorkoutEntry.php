<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class WorkoutEntry extends Model
{
    protected $fillable = [
        'workout_id',
        'workout_exercise_id',
        'weight',
        'weight_unit',
        'reps',
        'duration_seconds',
        'order',
    ];

    protected $casts = [
        'weight' => 'decimal:2',
        'weight_unit' => 'string',
        'reps' => 'integer',
        'duration_seconds' => 'integer',
        'order' => 'integer',
    ];

    public function workout(): BelongsTo
    {
        return $this->belongsTo(Workout::class);
    }

    public function exercise(): BelongsTo
    {
        return $this->belongsTo(WorkoutExercise::class, 'workout_exercise_id');
    }
}
