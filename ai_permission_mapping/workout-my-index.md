# workout-my-index

Permiso `workout-my-index` (o `workout-index`) en la API. Lee los entrenamientos del usuario autenticado.

## Files

- `routes\api.php` (middleware `permission_org:workout-my-index,workout-index`)
- `app\Http\Controllers\WorkoutMyController.php` (`index`, `show`; filtra por `user_id` del token)

## Routes protected

- `GET /workout-my -> WorkoutMyController@index`
- `GET /workout-my/{id} -> WorkoutMyController@show`

## Enforced by

- `app\Http\Middleware\CheckOrgPermission.php` (middleware `permission_org`)
- `WorkoutMyController::owned()` restringe cada consulta al `user_id` autenticado.