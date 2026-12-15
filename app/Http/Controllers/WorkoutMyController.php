<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AppliesSort;
use App\Http\Resources\DataSetResource;
use App\Models\Workout;
use App\Models\WorkoutSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WorkoutMyController extends Controller
{
    use AppliesSort;

    public function index(Request $request): DataSetResource
    {
        $query = Workout::with(['entries.exercise'])
            ->where('user_id', $request->user()->id);

        if ($filter = $request->get('filter')) {
            $query->where('notes', 'like', "%{$filter}%");
        }

        if ($date = $request->get('date')) {
            $query->whereDate('date', $date);
        }

        $query = $this->applySort($query, $request->get('sortBy'), $request->get('sortDesc'), ['date', 'id', 'created_at']);

        if (!$request->has('sortBy')) {
            $query->orderByDesc('date')->orderByDesc('id');
        }

        return new DataSetResource($query->paginate((int) $request->get('itemsPerPage', 10)));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->owned($request, $id)->load('entries.exercise'));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => 'required|date',
            'notes' => 'nullable|string',
            'entries' => 'required|array|min:1',
            'entries.*.workout_exercise_id' => 'required|integer|exists:workout_exercises,id',
            'entries.*.weight' => 'nullable|numeric|min:0',
            'entries.*.weight_unit' => 'required|in:kg,lb',
            'entries.*.reps' => 'nullable|integer|min:0',
            'entries.*.duration_seconds' => 'nullable|integer|min:1',
            'entries.*.order' => 'nullable|integer',
            'entries.*.schedule_interval_days' => 'nullable|integer|min:1',
        ]);

        $workout = Workout::create([
            'user_id' => $request->user()->id,
            'date' => $data['date'],
            'notes' => $data['notes'] ?? null,
        ]);

        $this->saveEntries($workout, $data['entries']);
        $this->syncSchedules($request, $data['entries']);

        return response()->json([
            'success' => __('messa.workout_create'),
            'data' => $workout->load('entries.exercise'),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $workout = $this->owned($request, $id);

        $data = $request->validate([
            'date' => 'sometimes|date',
            'notes' => 'nullable|string',
            'entries' => 'sometimes|array|min:1',
            'entries.*.workout_exercise_id' => 'required_with:entries|integer|exists:workout_exercises,id',
            'entries.*.weight' => 'nullable|numeric|min:0',
            'entries.*.weight_unit' => 'required_with:entries|in:kg,lb',
            'entries.*.reps' => 'nullable|integer|min:0',
            'entries.*.duration_seconds' => 'nullable|integer|min:1',
            'entries.*.order' => 'nullable|integer',
            'entries.*.schedule_interval_days' => 'nullable|integer|min:1',
        ]);

        $workout->update([
            'date' => $data['date'] ?? $workout->date,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $workout->notes,
        ]);

        if (isset($data['entries'])) {
            $this->saveEntries($workout, $data['entries']);
            $this->syncSchedules($request, $data['entries']);
        }

        return response()->json([
            'success' => __('messa.workout_update'),
            'data' => $workout->fresh()->load('entries.exercise'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $workout = Workout::where('user_id', $request->user()->id)->find($id);
        if ($workout) {
            $workout->delete();
        }

        return response()->json(['success' => __('messa.workout_delete')]);
    }

    private function owned(Request $request, int $id): Workout
    {
        return Workout::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function saveEntries(Workout $workout, array $entries): void
    {
        $workout->entries()->delete();

        foreach (array_values($entries) as $index => $entry) {
            $workout->entries()->create([
                'workout_exercise_id' => $entry['workout_exercise_id'],
                'weight' => $entry['weight'] ?? null,
                'weight_unit' => $entry['weight_unit'] ?? 'kg',
                'reps' => $entry['reps'] ?? null,
                'duration_seconds' => $entry['duration_seconds'] ?? null,
                'order' => $entry['order'] ?? $index,
            ]);
        }
    }

    /**
     * One schedule row per (user, exercise). Duplicated rows in the same workout
     * collapse: the last non-empty interval wins. No interval for an exercise
     * clears its schedule.
     */
    private function syncSchedules(Request $request, array $entries): void
    {
        $intervals = [];
        $touched = [];
        foreach ($entries as $entry) {
            if (empty($entry['workout_exercise_id'])) {
                continue;
            }
            $exerciseId = (int) $entry['workout_exercise_id'];
            $touched[$exerciseId] = true;
            $interval = $entry['schedule_interval_days'] ?? null;
            if ($interval !== null && $interval !== '') {
                $intervals[$exerciseId] = (int) $interval;
            }
        }

        $userId = $request->user()->id;

        foreach (array_keys($touched) as $exerciseId) {
            if (isset($intervals[$exerciseId])) {
                WorkoutSchedule::updateOrCreate(
                    ['user_id' => $userId, 'workout_exercise_id' => $exerciseId],
                    ['interval_days' => $intervals[$exerciseId]]
                );
                continue;
            }

            WorkoutSchedule::where('user_id', $userId)->where('workout_exercise_id', $exerciseId)->delete();
        }
    }
}