# workout-exercise-manage

Permiso `workout-exercise-manage` en la API. Crea, actualiza y elimina ejercicios del catálogo.

## Files

- `routes\api.php` (middleware `permission_org:workout-exercise-manage`)
- `app\Http\Controllers\WorkoutExerciseController.php` (`store`, `update`, `destroy`)

## Routes protected

- `POST /workout-exercise -> WorkoutExerciseController@store`
- `PUT /workout-exercise/{id} -> WorkoutExerciseController@update`
- `DELETE /workout-exercise/{id} -> WorkoutExerciseController@destroy`

## Enforced by

- `app\Http\Middleware\CheckOrgPermission.php` (middleware `permission_org`)

> El catálogo es global (sin `org_id`); no se aplica scope por organización.