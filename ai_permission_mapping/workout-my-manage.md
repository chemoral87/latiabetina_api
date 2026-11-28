# workout-my-manage

Permiso `workout-my-manage` (o `workout-manage`) en la API. Crea, actualiza y elimina entrenamientos del usuario autenticado.

## Files

- `routes\api.php` (middleware `permission_org:workout-my-manage,workout-manage`)
- `app\Http\Controllers\WorkoutMyController.php` (`store`, `update`, `destroy`; filtra por `user_id` del token)

## Routes protected

- `POST /workout-my -> WorkoutMyController@store`
- `PUT /workout-my/{id} -> WorkoutMyController@update`
- `DELETE /workout-my/{id} -> WorkoutMyController@destroy`

## Enforced by

- `app\Http\Middleware\CheckOrgPermission.php` (middleware `permission_org`)
- `WorkoutMyController` restringe cada consulta al `user_id` autenticado.