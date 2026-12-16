<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AppliesOrgPermissionScope;
use App\Http\Controllers\Concerns\AppliesSort;
use App\Http\Resources\DataSetResource;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Church\ChurchMember;
use App\Models\Church\ChurchMemberConsolidatorLog;

use App\Models\Church\ChurchMemberTrackingLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

class ChurchMemberController extends Controller
{
    use AppliesOrgPermissionScope;
    use AppliesSort;

    protected $user;

    protected string $path = '/church-members/';

    public function __construct() {
        $this->user = JWTAuth::user();
    }

    public function index(Request $request)
    {
        $query = ChurchMember::query();

        $hasAll = $this->hasChurchMemberAll();

        if ($hasAll) {
            // For church-member-all, apply org scope based on permitted orgs
            $query = $this->applyChurchMemberAllScope($query);
        } else {
            // For regular permissions, apply org permission scope
            $query = $this->applyOrgPermissionScope($query, $this->user, 'conso-sheet-index');
        }

        return $this->listTrackingResponse($query, $request);
    }

    /**
     * Manager tracking: every member in the caller's permitted orgs.
     */
    public function tracking(Request $request)
    {
        $query = ChurchMember::query();

        if ($this->hasChurchMemberAll()) {
            $query = $this->applyChurchMemberAllScope($query);
        } else {
            $query = $this->applyOrgPermissionScope($query, $this->user, 'church-member-index');
        }

        return $this->listTrackingResponse($query, $request);
    }

    /**
     * Personal tracking: members created by the caller, on their conso-sheets,
     * manually assigned to them, or created by their consolidator-group mates.
     */
    public function trackingMy(Request $request)
    {
        $query = ChurchMember::query();

        if ($this->hasChurchMemberAll()) {
            $query = $this->applyChurchMemberAllScope($query);
        } else {
            $query = $this->applyOrgPermissionScope($query, $this->user, 'church-member-my-index');
            $query = $this->applyMineScope($query);
        }

        return $this->listTrackingResponse($query, $request);
    }

    /**
     * Shared filters, subselects, eager loads, sort and pagination for the
     * tracking list endpoints.
     */
    private function listTrackingResponse($query, Request $request)
    {
        if ($request->has('status') && !empty($request->status)) {
            $query->where('status', $request->status);
        }

        $query = $this->applyOrgIdFilter($query, $request);

        if ($request->has('conso_sheet_id') && !empty($request->conso_sheet_id)) {
            $query->where('conso_sheet_id', $request->conso_sheet_id);
        }

        if ($request->boolean('has_phone')) {
            $query->whereNotNull('cellphone')->where('cellphone', '!=', '');
        }

        if ($request->has('gender') && !empty($request->gender)) {
            $query->where('gender', $request->gender);
        }

        if ($request->has('filter') && !empty($request->filter)) {
            $term = '%' . $request->filter . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                  ->orWhere('last_name', 'like', $term)
                  ->orWhere('cellphone', 'like', $term);
            });
        }

        // Pending contact: never contacted, or last contacted before today (date only).
        if ($request->boolean('pending_contact')) {
            $query->whereDoesntHave('trackingLogs', function ($q) {
                $q->whereDate('contact_datetime', '>=', now()->toDateString());
            });
        }


        $query->addSelect([
           'last_contacted' => ChurchMemberTrackingLog::query()
               ->selectRaw('MAX(contact_datetime)')
               ->whereColumn('church_member_id', 'church_members.id'),
           'last_contacted_by' => ChurchMemberTrackingLog::query()
               ->leftJoin('users', 'church_member_tracking_logs.created_by', '=', 'users.id')
               ->selectRaw("CASE WHEN users.id IS NOT NULL THEN CONCAT(users.name, ' ', users.last_name) ELSE 'Sistema' END as name")
               ->whereColumn('church_member_tracking_logs.church_member_id', 'church_members.id')
               ->orderByDesc('church_member_tracking_logs.contact_datetime')
               ->orderByDesc('church_member_tracking_logs.id')
               ->limit(1),
           'assigned_by' => ChurchMemberConsolidatorLog::query()
               ->leftJoin('users as assigner', 'church_member_consolidator_logs.changed_by', '=', 'assigner.id')
               ->selectRaw("CONCAT(assigner.name, ' ', assigner.last_name)")
               ->whereColumn('church_member_consolidator_logs.church_member_id', 'church_members.id')
               ->where('church_member_consolidator_logs.consolidator_id', $this->user->id)
               ->where('church_member_consolidator_logs.action', 'assigned')
               ->orderByDesc('church_member_consolidator_logs.id')
               ->limit(1),
       ]);
        $query->with(['creator' => function ($q) {
            $q->select('id', 'name', 'last_name')
                ->with(['consolidatorGroups' => function ($g) {
                    $g->select('id')->with(['users' => function ($u) {
                        $u->select('id', 'name', 'last_name');
                    }]);
                }]);
        }])->with('consolidators:id,name,last_name');

        $sortBy = $request->get('sortBy');
        $sortDesc = $request->get('sortDesc');

        $allowedSortColumns = ['id', 'name', 'last_name', 'cellphone', 'status', 'org_id', 'last_contacted', 'created_at'];

        if (!empty($sortBy)) {
            $query = $this->applySort($query, $sortBy, $sortDesc, $allowedSortColumns);
        } else {
            $query->orderByDesc('last_contacted');
        }

        $itemsPerPage = $request->get('itemsPerPage', 10);
        if ($itemsPerPage === '-1') {
            return response()->json(['data' => $query->get()]);
        }

        return new DataSetResource($query->paginate((int) $itemsPerPage));
    }

    public function show($id)    {
        $query = ChurchMember::query();
        // church-member-all applies org scope based on permitted orgs
        if ($this->hasChurchMemberAll()) {
            $query = $this->applyChurchMemberAllScope($query);
        } else {
            $query = $this->applyOrgPermissionScope($query, $this->user, 'church-member-index');
        }
        $member = $query->with('creator:id,name,last_name')
            ->with(['consolidators:id,name,last_name,second_last_name,email'])
            ->find($id);
        if (!$member) {
            abort(404, 'Miembro no encontrado o no tienes acceso a esta organizaciÃ³n.');
        }
        return response()->json($member);
    }

    public function create(\App\Http\Requests\StoreChurchMemberRequest $request)
    {
        $data = $request->validated();
        $data = $this->titleCaseNameFields($data);

        if ($request->filled('url_image') && str_starts_with($request->url_image, 'data:')) {
            try {
                $path = "ORG-{$request->org_id}{$this->path}";
                $treatedImage = treatImage($request->url_image, 95);
                $data['url_image'] = saveS3Blob($treatedImage, $path);
          
            } catch (\Throwable $e) {
                Log::error('ChurchMember create: image processing failed', [
                    'org_id'     => $request->org_id,
                    'exception'  => get_class($e),
                    'message'    => $e->getMessage(),
                    'at'         => $e->getFile() . ':' . $e->getLine(),
                ]);
                unset($data['url_image']);
            }
        }

        // Set default status if not provided
if (!isset($data['status'])) {
    $data['status'] = 'ACTIVO';
}

$data['created_by'] = $this->user->id;

$member = ChurchMember::create($data);

        // â”€â”€ WhatsApp bienvenida (no bloquea el response) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
        // Se envÃ­a: "hola {name}, Bienvenido a la Iglesia Avivamiento Monterrey."
        // Solo si hay cellphone. Usa la misma infraestructura que WhatsAppController.php:43 (queue whatsapp)
        if (!empty($member->cellphone)) {
            try {
                $welcome = "hola {$member->name} {$member->last_name}, Bienvenido a la Iglesia Avivamiento Monterrey.";
                $botUrl      = config('services.whatsapp.bot_url');
                $botPassword = config('services.whatsapp.password');
                $isDebug     = config('services.whatsapp.debug', false);

                if (!empty($botUrl) && !empty($botPassword)) {
                    SendWhatsAppMessageJob::dispatch(
                        $member->cellphone,
                        $welcome,
                        null, // mediaUrl
                        $botUrl,
                        $botPassword,
                        $isDebug
                    );
                } else {
                    Log::warning('WhatsApp welcome skipped: bot_url/bot_password not configured', [
                        'member_id' => $member->id,
                    ]);
                }
            } catch (\Throwable $e) {
                // No romper la creaciÃ³n si falla el dispatch
                Log::error('WhatsApp welcome dispatch failed: ' . $e->getMessage(), [
                    'member_id' => $member->id,
                    'phone'     => $member->cellphone,
                ]);
            }
        }

        return response()->json([
            'success' => __('messa.church-member_create'),
            'data' => $member->append('url_image_s3'), // Includes status field
        ], 201);
    }

    public function update(\App\Http\Requests\UpdateChurchMemberRequest $request, $id)
    {
        $logCtx = ['member_id' => $id, 'user_id' => $this->user?->id];

        try {
            $member = ChurchMember::findOrFail($id);

            $data = $request->validated();
            $data = $this->titleCaseNameFields($data);

            if ($request->filled('url_image') && str_starts_with($request->url_image, 'data:')) {
                try {
                    $path = "ORG-{$member->org_id}{$this->path}";
                    $treatedImage = treatImage($request->url_image, 95);
                    $data['url_image'] = saveS3Blob($treatedImage, $path, $member->url_image);
                    if ($data['url_image'] === null) {
                        // S3 upload failed (saveS3Blob already logged): keep the
                        // existing photo instead of wiping it with null.
                        unset($data['url_image']);
                        Log::warning('ChurchMember update: S3 upload returned null, keeping existing image', $logCtx);
                    }
                } catch (\Throwable $e) {
                    Log::error('ChurchMember update: image processing failed', $logCtx + [
                        'exception' => get_class($e),
                        'message'   => $e->getMessage(),
                        'at'        => $e->getFile() . ':' . $e->getLine(),
                    ]);
                    throw $e;
                }
            }

            $member->update($data);

            try {
                $result = $member->append('url_image_s3');
            } catch (\Throwable $e) {
                Log::error('ChurchMember update: url_image_s3 accessor failed', $logCtx + [
                    'exception' => get_class($e),
                    'message'   => $e->getMessage(),
                    'at'        => $e->getFile() . ':' . $e->getLine(),
                    'url_image' => is_string($member->url_image) ? substr($member->url_image, 0, 120) : gettype($member->url_image),
                ]);
                throw $e;
            }

            return response()->json([
                'success' => __('messa.church-member_update'),
                'data' => $result,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('ChurchMember update: failed', $logCtx + [
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
                'at'        => $e->getFile() . ':' . $e->getLine(),
                'status'    => method_exists($e, 'getStatusCode') ? $e->getStatusCode() : null,
            ]);
            throw $e;
        }
    }

    public function delete($id)
    {
        $member = ChurchMember::findOrFail($id);
        $member->delete();
        return response()->json(['success' => __('messa.church-member_delete')]);
    }

    public function updateStatus(Request $request, $id)
    {
        $member = $this->findMemberInScope($id);

        $request->validate([
            'status' => 'required|in:ACTIVO,NO CONTESTA,NO MOLESTAR,VISITA',
            'reason' => 'nullable|string|max:1000',
        ]);

        $newStatus = $request->status;
        $oldStatus = $member->status ?? 'ACTIVO';

        if ($oldStatus !== $newStatus) {
            $member->status = $newStatus;
            $member->save();

            $member->statusLogs()->create([
                'new_status' => $newStatus,
                'reason'     => $request->reason,
                'changed_by' => $this->user->id,
            ]);
        }

        return response()->json([
            'success' => __('messa.church-member_status_update'),
            'data' => $member,
        ]);
    }

    public function statusLogs(Request $request, $id)
    {
        $member = $this->findMemberInScope($id);

        $logs = $member->statusLogs()
            ->with('changer')
            ->orderByDesc('id')
            ->get();

        return response()->json($logs);
    }
    public function consolidators($id)
    {
        $member = $this->findMemberInScope($id);

        $consolidators = $member->consolidators()
            ->select('id', 'name', 'last_name', 'second_last_name', 'email')
            ->get();

        return response()->json($consolidators);
    }

    public function syncConsolidators(Request $request, $id)
    {
        $member = $this->findMemberInScope($id);

        // Some clients accidentally double-wrap the payload as
        // {"consolidator_ids": {"consolidator_ids": [...]}} â€” unwrap it before validating.
        $payload = $request->input('consolidator_ids');
        if (is_array($payload) && array_key_exists('consolidator_ids', $payload)) {
            $request->merge(['consolidator_ids' => $payload['consolidator_ids']]);
        }

        // Validate input
        $request->validate([
            'consolidator_ids'   => 'nullable|array',
            'consolidator_ids.*' => 'integer|exists:users,id',
        ]);

        // Validate that each user can see consolidations in this member's org.
        // Mirrors ConsoSheetController::consolidators() so the picker never
        // offers a user this check would reject.
        $candidateIds = collect($request->consolidator_ids)->unique()->values();
        $invalidUserIds = $candidateIds->filter(function ($userId) use ($member) {
            $candidate = User::find($userId);
            if (!$candidate) {
                return true;
            }
            $orgIds = array_unique(array_merge(
                $candidate->getOrgsByPermission('conso-sheet-index'),
                $candidate->getOrgsByPermission('conso-sheet-my-index'),
            ));
            return !in_array($member->org_id, $orgIds);
        });
        if ($invalidUserIds->isNotEmpty()) {
            return response()->json(['error' => 'Some users do not have the required permission.'], 400);
        }

        // Get current consolidator IDs before sync
        $oldIds = $member->consolidators()->pluck('users.id')->toArray();
        $newIds = $candidateIds->toArray();

        $member->consolidators()->sync($newIds);

        // Auto-assign consolidator group mates: if any of the newly assigned
        // consolidators belong to a group, all other members of that group get
        // added as consolidators too (without removing existing ones).
        // The member creator is skipped: they already keep visibility through
        // created_by and would otherwise be listed twice on the tracking row.
        $groupMateIds = array_values(array_filter(
            $this->collectGroupMateIds($newIds, $oldIds),
            fn ($id) => (int) $id !== (int) $member->created_by,
        ));
        if (!empty($groupMateIds)) {
            $currentIds = $member->consolidators()->pluck('users.id')->toArray();
            $toAdd = array_values(array_diff($groupMateIds, $currentIds));
            if (!empty($toAdd)) {
                $member->consolidators()->attach($toAdd);
                foreach ($toAdd as $consolidatorId) {
                    ChurchMemberConsolidatorLog::create([
                        'church_member_id' => $member->id,
                        'consolidator_id'  => $consolidatorId,
                        'action'           => 'assigned',
                        'changed_by'       => $this->user->id,
                    ]);
                }
            }
        }

        // Log assignments and unassignments
        $addedIds = array_values(array_diff($newIds, $oldIds));
        $removedIds = array_values(array_diff($oldIds, $newIds));

        foreach ($addedIds as $consolidatorId) {
            ChurchMemberConsolidatorLog::create([
                'church_member_id' => $member->id,
                'consolidator_id'  => $consolidatorId,
                'action'           => 'assigned',
                'changed_by'       => $this->user->id,
            ]);
        }

        foreach ($removedIds as $consolidatorId) {
            ChurchMemberConsolidatorLog::create([
                'church_member_id' => $member->id,
                'consolidator_id'  => $consolidatorId,
                'action'           => 'unassigned',
                'changed_by'       => $this->user->id,
            ]);
        }

        $consolidators = $member->consolidators()
            ->select('id', 'name', 'last_name', 'second_last_name', 'email')
            ->get();

        return response()->json([
            'success' => 'Consolidadores actualizados',
            'data'    => $consolidators,
        ]);
    }

    public function consolidatorLogs(Request $request, $id)
    {
        $member = $this->findMemberInScope($id);

        $logs = ChurchMemberConsolidatorLog::where('church_member_id', $member->id)
            ->with('consolidator:id,name,last_name,email')
            ->with('changer:id,name,last_name')
            ->orderByDesc('id')
            ->get();

        return response()->json($logs);
    }

    public function consolidatorLogsIndex(Request $request)
    {
        $query = ChurchMemberConsolidatorLog::query()
            ->with('consolidator:id,name,last_name,email')
            ->with('changer:id,name,last_name')
            ->with('churchMember:id,name,last_name,org_id');

        // Filter by member's org based on permission
        if ($this->hasChurchMemberAll()) {
            $orgIds = $this->user->getOrgsByPermission('church-member-all');
        } else {
            $orgIds = array_unique(array_merge(
                $this->user->getOrgsByPermission('conso-sheet-index'),
                $this->user->getOrgsByPermission('church-member-consolidator-assign'),
            ));
        }

        // No org scope means no visible history; never fall through to an
        // unfiltered query.
        if (empty($orgIds)) {
            $orgIds = [-1];
        }
        $query->whereHas('churchMember', function ($q) use ($orgIds) {
            $q->whereIn('org_id', $orgIds);
        });

        if ($request->has('filter') && !empty($request->filter)) {
            $term = '%' . $request->filter . '%';
            $query->where(function ($q) use ($term) {
                $q->whereHas('consolidator', function ($q2) use ($term) {
                    $q2->where('name', 'like', $term)
                       ->orWhere('last_name', 'like', $term)
                       ->orWhere('email', 'like', $term);
                })->orWhereHas('changer', function ($q2) use ($term) {
                    $q2->where('name', 'like', $term)
                       ->orWhere('last_name', 'like', $term);
                })->orWhereHas('churchMember', function ($q2) use ($term) {
                    $q2->where('name', 'like', $term)
                       ->orWhere('last_name', 'like', $term);
                });
            });
        }

        if ($request->has('action') && !empty($request->action)) {
            $query->where('action', $request->action);
        }

        $page = $request->get('page', 1);
        $itemsPerPage = $request->get('itemsPerPage', 10);
        $sortBy = $request->get('sortBy', ['id']);
        $sortDesc = $request->get('sortDesc', [true]);

        if (!empty($sortBy) && is_array($sortBy)) {
            $query = $this->applySort($query, $sortBy, $sortDesc);
        }

        return new DataSetResource($query->paginate($itemsPerPage, ['*'], 'page', $page));
    }

    public function trackingLogsMy(Request $request)
    {
        $query = ChurchMemberTrackingLog::query()
            ->with('churchMember:id,name,last_name,cellphone')
            ->where('created_by', $this->user->id);

        // Filter by member's org based on permission
        $orgIds = $this->hasChurchMemberAll()
            ? $this->user->getOrgsByPermission('church-member-all')
            : $this->user->getOrgsByPermission('church-member-my-index');

        if (empty($orgIds)) {
            $query->whereRaw('1 = 0');
        } else {
            $query->whereHas('churchMember', function ($q) use ($orgIds) {
                $q->whereIn('org_id', $orgIds);
            });
        }

        if ($request->has('filter') && !empty($request->filter)) {
            $term = '%' . $request->filter . '%';
            $query->where(function ($q) use ($term) {
                $q->whereHas('churchMember', function ($q2) use ($term) {
                    $q2->where('name', 'like', $term)
                       ->orWhere('last_name', 'like', $term)
                       ->orWhere('cellphone', 'like', $term);
                })->orWhere('medium', 'like', $term)
                  ->orWhere('description', 'like', $term);
            });
        }

        if ($request->has('medium') && !empty($request->medium)) {
            $query->where('medium', $request->medium);
        }

        if ($request->has('date_from') && !empty($request->date_from)) {
            $query->where('contact_datetime', '>=', $request->date_from);
        }

        if ($request->has('date_to') && !empty($request->date_to)) {
            $query->where('contact_datetime', '<=', $request->date_to . ' 23:59:59');
        }

        $page = $request->get('page', 1);
        $itemsPerPage = $request->get('itemsPerPage', 10);
        $sortBy = $request->get('sortBy', ['contact_datetime']);
        $sortDesc = $request->get('sortDesc', [true]);

        if (!empty($sortBy) && is_array($sortBy)) {
            $query = $this->applySort($query, $sortBy, $sortDesc);
        }

        return new DataSetResource($query->paginate($itemsPerPage, ['*'], 'page', $page));
    }

    /**
     * Resumen del payload para logs: nunca vuelca el base64 completo de la imagen.
     */
    private function summarizePayload(array $data): array
    {
        $summary = [];
        foreach ($data as $key => $value) {
            if ($key === 'url_image' && is_string($value)) {
                $summary[$key] = str_starts_with($value, 'data:')
                    ? 'data-uri len=' . strlen($value)
                    : 'ref len=' . strlen($value) . ' prefix=' . substr($value, 0, 60);
            } elseif (is_string($value) && strlen($value) > 200) {
                $summary[$key] = substr($value, 0, 200) . '... (len=' . strlen($value) . ')';
            } else {
                $summary[$key] = $value;
            }
        }
        return $summary;
    }

    private function findMemberInScope($id): ChurchMember
    {
        $query = ChurchMember::query();
        // church-member-all applies org scope based on permitted orgs
        if ($this->hasChurchMemberAll()) {
            $query = $this->applyChurchMemberAllScope($query);
        } else {
            $query = $this->applyOrgPermissionScope($query, $this->user, 'conso-sheet-index');
        }
        return $query->findOrFail($id);
    }

    // ── "My" endpoints (consolidation-my pages) ──────────────────────────

    /**
     * List members visible to the caller through the mine scope, optionally
     * restricted to one of their sheets.
     */
    public function indexMy(Request $request)
    {
        $query = ChurchMember::query();
        $query = $this->applyOrgPermissionScope($query, $this->user, 'church-member-my-index');
        $query = $this->applyMineScope($query);

        if ($request->filled('conso_sheet_id')) {
            $query->where('conso_sheet_id', $request->conso_sheet_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $itemsPerPage = $request->get('itemsPerPage', 10);
        if ($itemsPerPage === '-1') {
            return response()->json(['data' => $query->get()]);
        }

        return new DataSetResource($query->paginate((int) $itemsPerPage));
    }

    /**
     * Show one member the caller can see through the mine scope.
     */
    public function showMy($id)
    {
        $member = $this->findMemberInMyScope($id);
        return response()->json(
            $member->load(['creator:id,name,last_name', 'consolidators:id,name,last_name,second_last_name,email'])
        );
    }

    /**
     * Create a member. The conso sheet (when given) must be visible to the
     * caller through the mine scope.
     */
    public function createMy(\App\Http\Requests\StoreChurchMemberRequest $request)
    {
        $data = $request->validated();
        $data = $this->titleCaseNameFields($data);

        if (!empty($data['conso_sheet_id'])) {
            $sheet = $this->findMySheetOrFail((int) $data['conso_sheet_id']);
            $data['org_id'] = $sheet->org_id;
        }

        $data['created_by'] = $this->user->id;
        if (!isset($data['status'])) {
            $data['status'] = 'ACTIVO';
        }

        if ($request->filled('url_image') && str_starts_with($request->url_image, 'data:')) {
            try {
                $path = "ORG-{$data['org_id']}{$this->path}";
                $treatedImage = treatImage($request->url_image, 95);
                $data['url_image'] = saveS3Blob($treatedImage, $path);
                if ($data['url_image'] === null) {
                    unset($data['url_image']);
                }
            } catch (\Throwable $e) {
                unset($data['url_image']);
            }
        } elseif ($request->filled('url_image')) {
            unset($data['url_image']);
        }

        $member = ChurchMember::create($data);
        return response()->json([
            'success' => __('messa.church-member_create'),
            'data' => $member->append('url_image_s3'),
        ], 201);
    }

    /**
     * Update a member visible to the caller through the mine scope.
     */
    public function updateMy(\App\Http\Requests\UpdateChurchMemberRequest $request, $id)
    {
        $member = $this->findMemberInMyScope($id);

        $data = $request->validated();
        $data = $this->titleCaseNameFields($data);
        unset($data['conso_sheet_id'], $data['created_by'], $data['org_id']);

        if ($request->filled('url_image') && str_starts_with($request->url_image, 'data:')) {
            try {
                $path = "ORG-{$member->org_id}{$this->path}";
                $treatedImage = treatImage($request->url_image, 95);
                $data['url_image'] = saveS3Blob($treatedImage, $path, $member->url_image);
                if ($data['url_image'] === null) {
                    unset($data['url_image']);
                }
            } catch (\Throwable $e) {
                unset($data['url_image']);
            }
        } elseif ($request->filled('url_image')) {
            unset($data['url_image']);
        }

        $member->update($data);
        return response()->json([
            'success' => __('messa.church-member_update'),
            'data' => $member->append('url_image_s3'),
        ]);
    }

    /**
     * Delete a member visible to the caller through the mine scope.
     */
    public function deleteMy($id)
    {
        $member = $this->findMemberInMyScope($id);
        $member->delete();
        return response()->json(['success' => __('messa.church-member_delete')]);
    }

    /**
     * Update status for a member visible to the caller through the mine scope.
     */
    public function updateStatusMy(Request $request, $id)
    {
        $member = $this->findMemberInMyScope($id);

        $request->validate([
            'status' => 'required|in:ACTIVO,NO CONTESTA,NO MOLESTAR,VISITA',
            'reason' => 'nullable|string|max:1000',
        ]);

        $newStatus = $request->status;
        $oldStatus = $member->status ?? 'ACTIVO';

        if ($oldStatus !== $newStatus) {
            $member->status = $newStatus;
            $member->save();

            $member->statusLogs()->create([
                'new_status' => $newStatus,
                'reason'     => $request->reason,
                'changed_by' => $this->user->id,
            ]);
        }

        return response()->json([
            'success' => __('messa.church-member_status_update'),
            'data'    => $member,
        ]);
    }

    private function findMemberInMyScope($id): ChurchMember
    {
        $query = ChurchMember::query();
        $query = $this->applyOrgPermissionScope($query, $this->user, 'church-member-my-index');
        $query = $this->applyMineScope($query);
        return $query->findOrFail($id);
    }

    private function findMySheetOrFail(int $sheetId): \App\Models\ConsoSheet
    {
        $query = \App\Models\ConsoSheet::query()
            ->where(function ($q) {
                $groupMateIds = $this->user->groupMateIds();
                $q->where('created_by', $this->user->id);
                if (!empty($groupMateIds)) {
                    $q->orWhereIn('created_by', $groupMateIds);
                }
            });
        $query = $this->applyOrgPermissionScope($query, $this->user, 'conso-sheet-my-index');
        return $query->findOrFail($sheetId);
    }

    /**
     * Title-case the member's name fields. Str::title keeps accents intact.
     */
    private function titleCaseNameFields(array $data): array
    {
        foreach (['name', 'last_name', 'second_last_name'] as $field) {
            if (isset($data[$field]) && is_string($data[$field]) && $data[$field] !== '') {
                $data[$field] = Str::title($data[$field]);
            }
        }

        return $data;
    }

    private function hasChurchMemberAll(): bool
    {
        if (!$this->user) {
            return false;
        }
        try {
            if (method_exists($this->user, 'hasPermissionTo') && $this->user->hasPermissionTo('church-member-all')) {
                return true;
            }
        } catch (\Throwable $e) {
            // fall through to getOrgsByPermission
        }
        return !empty($this->user->getOrgsByPermission('church-member-all'));
    }

    private function applyChurchMemberAllScope($query)
    {
        $orgIds = $this->user->getOrgsByPermission('church-member-all');
        if (!empty($orgIds)) {
            return $query->whereIn('org_id', $orgIds);
        }
        // No organizations with this permission - return no results
        return $query->whereRaw('1 = 0');
    }

    private function applyMineScope($query)
    {
        $groupMateIds = $this->user->groupMateIds();

        // Every branch must live inside the same group: a root-level orWhere
        // would escape the outer constraints (org scope, find($id)) because
        // `AND` binds tighter than `OR`.
        return $query->where(function ($q) use ($groupMateIds) {
            $q->where('created_by', $this->user->id)
              ->orWhere(function ($q) use ($groupMateIds) {
                if (!empty($groupMateIds)) {
                    $q->whereIn('created_by', $groupMateIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
              })->orWhereHas('consoSheet', function ($q) {
                $q->where('created_by', $this->user->id);
              })->orWhereHas('consolidators', function ($q) {
                $q->where('users.id', $this->user->id);
              })->orWhereHas('consolidators', function ($q) use ($groupMateIds) {
                if (!empty($groupMateIds)) {
                    $q->whereIn('users.id', $groupMateIds);
                } else {
                    $q->whereRaw('1 = 0');
                }
              });
        });
    }

    /**
     * Collect group-mate IDs for all newly assigned consolidators (not already present).
     *
     * @param  int[]  $newIds
     * @param  int[]  $oldIds
     * @return int[]
     */
    private function collectGroupMateIds(array $newIds, array $oldIds): array
    {
        $addedIds = array_values(array_diff($newIds, $oldIds));
        if (empty($addedIds)) {
            return [];
        }

        $groupIds = \App\Models\ConsolidatorGroup::query()
            ->whereHas('users', fn ($q) => $q->whereIn('users.id', $addedIds))
            ->pluck('id')
            ->all();

        if (empty($groupIds)) {
            return [];
        }

        return \App\Models\ConsolidatorGroup::query()
            ->whereIn('id', $groupIds)
            ->with('users:id')
            ->get()
            ->pluck('users')
            ->flatten()
            ->pluck('id')
            ->unique()
            ->reject(fn ($id) => in_array($id, $newIds))
            ->values()
            ->all();
    }
}