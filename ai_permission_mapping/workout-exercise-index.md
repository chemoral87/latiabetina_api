# workout-exercise-index

Permiso `workout-exercise-index` en la API. Lee el catálogo de ejercicios.

## Files

- `routes\api.php` (middleware `permission_org:workout-exercise-index`)
- `app\Http\Controllers\WorkoutExerciseController.php` (`index`, `show`)

## Routes protected

- `GET /workout-exercise -> WorkoutExerciseController@index`
- `GET /workout-exercise/{id} -> WorkoutExerciseController@show`

## Enforced by

- `app\Http\Middleware\CheckOrgPermission.php` (middleware `permission_org`)

> El catálogo es global (sin `org_id`); no se aplica scope por organización.