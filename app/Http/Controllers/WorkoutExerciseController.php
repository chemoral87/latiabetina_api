<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AppliesSort;
use App\Http\Resources\DataSetResource;
use App\Models\WorkoutExercise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
        $grip = $request->input('grip');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueNameRule($grip)],
            'muscles' => 'nullable|array',
            'muscles.*' => 'string|max:100',
            'grip' => 'nullable|in:prono,neutral,supino',
            'photos' => 'nullable|array',
            'photos.*' => 'string',
        ], [
            'name.unique' => $this->duplicateNameMessage($grip),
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

        // exists() (not has()) so an explicit `"grip": null` clears the grip.
        $grip = $request->exists('grip') ? $request->input('grip') : $exercise->grip;

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', $this->uniqueNameRule($grip, $id)],
            'muscles' => 'nullable|array',
            'muscles.*' => 'string|max:100',
            'grip' => 'nullable|in:prono,neutral,supino',
            'photos' => 'nullable|array',
            'photos.*' => 'string',
        ], [
            'name.unique' => $this->duplicateNameMessage($grip),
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
     * Name must be unique per grip position, so the same exercise name is
     * allowed with a different grip (prono / neutral / supino).
     */
    private function uniqueNameRule(mixed $grip, ?int $ignoreId = null): \Illuminate\Validation\Rules\Unique
    {
        $rule = Rule::unique('workout_exercises', 'name')->where(
            static fn ($query) => is_string($grip) && $grip !== ''
                ? $query->where('grip', $grip)
                : $query->whereNull('grip')
        );

        return $ignoreId ? $rule->ignore($ignoreId) : $rule;
    }

    /**
     * Message for the name+grip duplicate rule. The framework default
     * ("El valor del campo name ya está en uso") hides that uniqueness is per
     * grip, so mark and mark-less exercises are told apart.
     */
    private function duplicateNameMessage(mixed $grip): string
    {
        return is_string($grip) && $grip !== ''
            ? __('messa.workout_exercise_name_grip_unique')
            : __('messa.workout_exercise_name_no_grip_unique');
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