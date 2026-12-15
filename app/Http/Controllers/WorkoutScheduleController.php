<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\DataSetResource;
use App\Models\WorkoutEntry;
use App\Models\WorkoutSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final class WorkoutScheduleController extends Controller
{
    /**
     * The user's exercise schedules plus what the last logged session looked
     * like, so the calendar can project "ghost" days on the client.
     */
    public function index(Request $request): DataSetResource
    {
        $schedules = WorkoutSchedule::with('exercise:id,name,grip')
            ->where('user_id', $request->user()->id)
            ->get();

        $lastSessions = $this->lastSessions($request->user()->id, $schedules->pluck('workout_exercise_id')->all());

        $items = $schedules->map(function (WorkoutSchedule $schedule) use ($lastSessions): array {
            $session = $lastSessions[$schedule->workout_exercise_id] ?? null;

            return [
                'id' => $schedule->id,
                'workout_exercise_id' => $schedule->workout_exercise_id,
                'name' => $schedule->exercise?->name,
                'grip' => $schedule->exercise?->grip,
                'interval_days' => $schedule->interval_days,
                'last_date' => $session['last_date'] ?? null,
                'summary' => $session['summary'] ?? null,
                'previous' => $session['previous'] ?? null,
            ];
        })->values();

        $total = $items->count();
        $perPage = (int) $request->get('itemsPerPage', 10);
        if ($perPage <= 0) {
            $perPage = $total ?: 1;
        }
        $page = (int) $request->get('page', 1);

        return new DataSetResource(new LengthAwarePaginator($items->forPage($page, $perPage), $total, $perPage, $page));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'workout_exercise_id' => 'required|integer|exists:workout_exercises,id',
            'interval_days' => 'required|integer|min:1',
        ]);

        // One row per user + exercise: POST upserts so re-programming the same
        // exercise updates it instead of hitting the unique index.
        $schedule = WorkoutSchedule::updateOrCreate(
            ['user_id' => $request->user()->id, 'workout_exercise_id' => $data['workout_exercise_id']],
            ['interval_days' => $data['interval_days']]
        );

        return response()->json([
            'success' => __('messa.workout_schedule_create'),
            'data' => $schedule->load('exercise:id,name,grip'),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $schedule = $this->owned($request, $id);

        $data = $request->validate([
            'interval_days' => 'required|integer|min:1',
        ]);

        $schedule->update(['interval_days' => $data['interval_days']]);

        return response()->json([
            'success' => __('messa.workout_schedule_update'),
            'data' => $schedule->fresh()->load('exercise:id,name,grip'),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        // Idempotent: deleting an already-missing row succeeds.
        $schedule = WorkoutSchedule::where('user_id', $request->user()->id)->find($id);
        if ($schedule) {
            $schedule->delete();
        }

        return response()->json(['success' => __('messa.workout_schedule_delete')]);
    }

    private function owned(Request $request, int $id): WorkoutSchedule
    {
        return WorkoutSchedule::where('user_id', $request->user()->id)->findOrFail($id);
    }

    /**
     * Per exercise: the date of the latest workout that logged it, the totals of
     * that day's rows, and the totals of the session before it (so the day page
     * can show what is still missing). Rows: sum of reps, average weight, sum of
     * total, sum of duration.
     *
     * @param  array<int, int>  $exerciseIds
     * @return array<int, array{last_date: ?string, summary: ?array<string, mixed>, previous: ?array<string, mixed>}>
     */
    private function lastSessions(int $userId, array $exerciseIds): array
    {
        if ($exerciseIds === []) {
            return [];
        }

        $rows = WorkoutEntry::query()
            ->join('workouts', 'workouts.id', '=', 'workout_entries.workout_id')
            ->where('workouts.user_id', $userId)
            ->whereIn('workout_entries.workout_exercise_id', $exerciseIds)
            ->orderByDesc('workouts.date')
            ->orderBy('workout_entries.id')
            ->get([
                'workout_entries.workout_exercise_id',
                'workouts.date',
                'workout_entries.weight',
                'workout_entries.weight_unit',
                'workout_entries.reps',
                'workout_entries.duration_seconds',
            ]);

        return $rows->groupBy('workout_exercise_id')
            ->map(fn (Collection $exerciseRows): array => $this->sessionStats($exerciseRows))
            ->all();
    }

    /**
     * @param  Collection<int, WorkoutEntry>  $rows  one exercise's rows, newest date first
     */
    private function sessionStats(Collection $rows): array
    {
        $dates = $rows->map(fn (WorkoutEntry $row): string => (string) $row->date)->unique()->values();
        $lastDate = (string) $dates->first();
        $previousDate = $dates->count() > 1 ? (string) $dates->get(1) : null;

        return [
            'last_date' => $lastDate,
            'summary' => $this->totalsByDate($rows, $lastDate),
            'previous' => $previousDate === null ? null : $this->totalsByDate($rows, $previousDate),
        ];
    }

    /**
     * @param  Collection<int, WorkoutEntry>  $rows
     * @return array{reps: int, weight_avg: ?float, weight_unit: ?string, total: float, duration: int}
     */
    private function totalsByDate(Collection $rows, string $date): array
    {
        $session = $rows->filter(fn (WorkoutEntry $row): bool => (string) $row->date === $date);

        // shortcut: one unit per session. Mixed units average only the first unit seen.
        $unit = $session->first(fn (WorkoutEntry $row): bool => $row->weight !== null)?->weight_unit;
        $weights = $session->filter(fn (WorkoutEntry $row): bool => $row->weight !== null && $row->weight_unit === $unit);

        return [
            'reps' => (int) $session->sum(fn (WorkoutEntry $row): int => (int) $row->reps),
            'weight_avg' => $weights->isEmpty() ? null : round((float) $weights->avg(fn (WorkoutEntry $row): float => (float) $row->weight), 2),
            'weight_unit' => $unit,
            'total' => round($session->sum(fn (WorkoutEntry $row): float => (float) $row->weight * (int) $row->reps), 2),
            'duration' => (int) $session->sum(fn (WorkoutEntry $row): int => (int) $row->duration_seconds),
        ];
    }
}
