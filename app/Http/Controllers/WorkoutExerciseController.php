<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AppliesSort;
use App\Http\Resources\DataSetResource;
use App\Models\WorkoutExercise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class WorkoutExerciseController extends Controller
{
    use AppliesSort;

    private const PHOTO_PATH = 'WORKOUT/exercises/';

    public function index(Request $request): DataSetResource
    {
        $query = WorkoutExercise::query();

        if ($filter = $request->get('filter')) {
            $query->where('name', 'like', "%{$filter}%");
        }

        foreach ((array) $request->input('muscles', []) as $muscle) {
            if (is_string($muscle) && $muscle !== '') {
                $query->whereJsonContains('muscles', $muscle);
            }
        }

        $query = $this->applySort($query, $request->get('sortBy'), $request->get('sortDesc'), ['name', 'id', 'created_at']);

        if (!$request->has('sortBy')) {
            $query->orderBy('name');
        }

        $perPage = (int) $request->get('itemsPerPage', 10);
        if ($perPage === -1) {
            $perPage = $query->count() ?: 1;
        }

        return new DataSetResource($query->paginate($perPage));
    }

    public function show(int $id): WorkoutExercise
    {
        return WorkoutExercise::findOrFail($id);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:workout_exercises,name',
            'muscles' => 'nullable|array',
            'muscles.*' => 'string|max:100',
            'photos' => 'nullable|array',
            'photos.*' => 'string',
        ]);

        $data['photos'] = $this->storePhotos($request->input('photos', []));

        $exercise = WorkoutExercise::create($data);

        return response()->json([
            'success' => __('messa.workout_exercise_create'),
            'data' => $exercise,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $exercise = WorkoutExercise::findOrFail($id);

        $data = $request->validate([
            'name' => 'sometimes|string|max:255|unique:workout_exercises,name,' . $id,
            'muscles' => 'nullable|array',
            'muscles.*' => 'string|max:100',
            'photos' => 'nullable|array',
            'photos.*' => 'string',
        ]);

        if ($request->has('photos')) {
            $data['photos'] = $this->storePhotos($request->input('photos', []), $exercise->photos ?? []);
        }

        $exercise->update($data);

        return response()->json([
            'success' => __('messa.workout_exercise_update'),
            'data' => $exercise->fresh(),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $exercise = WorkoutExercise::find($id);
        if ($exercise) {
            foreach ($exercise->photos ?? [] as $photo) {
                deleteS3($photo);
            }
            $exercise->delete();
        }

        return response()->json(['success' => __('messa.workout_exercise_delete')]);
    }

    /**
     * Turn incoming base64 photos into S3 paths, keep existing paths as-is, and
     * delete files that were removed from the ordered list.
     */
    private function storePhotos(array $photos, array $previous = []): array
    {
        $paths = [];

        foreach ($photos as $photo) {
            if (!is_string($photo) || $photo === '') {
                continue;
            }

            if (str_starts_with($photo, 'data:')) {
                $treated = treatImage($photo, 80);
                $paths[] = saveS3Blob($treated, self::PHOTO_PATH . Str::uuid() . '.webp');
                continue;
            }

            $paths[] = $photo;
        }

        foreach (array_diff($previous, $paths) as $removed) {
            deleteS3($removed);
        }

        return array_values(array_filter($paths));
    }
}