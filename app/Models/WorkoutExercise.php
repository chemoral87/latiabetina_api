<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class WorkoutExercise extends Model
{
    protected $fillable = [
        'name',
        'muscles',
        'grip',
        'photos',
    ];

    protected $casts = [
        'muscles' => 'array',
        'photos' => 'array',
    ];

    protected $appends = ['photos_urls'];

    public function entries(): HasMany
    {
        return $this->hasMany(WorkoutEntry::class);
    }

    /**
     * Public URLs for `photos`, in the same order. The raw paths stay visible so
     * the edit form can send still-valid photos back without re-uploading them.
     */
    public function getPhotosUrlsAttribute(): array
    {
        return array_map(
            static fn ($path): string => permanentUrlS3(is_string($path) ? $path : null),
            $this->photos ?? []
        );
    }
}
