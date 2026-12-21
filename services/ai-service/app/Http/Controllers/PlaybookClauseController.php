<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Embedding;
use App\Models\PlaybookClause;
use App\Services\AuthService;
use App\Services\PlaybookAuditClient;
use App\Services\RealtimeEventPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlaybookClauseController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly PlaybookAuditClient $auditClient,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $clauses = PlaybookClause::orderBy('category')
            ->orderBy('clause_code')
            ->get();

        return response()->json(['data' => $clauses]);
    }

    public function history(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        PlaybookClause::findOrFail($id);

        $logs = AuditLog::where('entity_type', 'PlaybookClause')
            ->where('entity_id', $id)
            ->orderByDesc('performed_at')
            ->orderByDesc('audit_id')
            ->get();

        return response()->json(['data' => $logs]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'clause_code'   => ['required', 'string', 'max:30', 'unique:playbook_clauses,clause_code'],
            'title'         => ['required', 'string', 'max:150'],
            'category'      => ['required', 'string', 'max:100'],
            'standard_text' => ['required', 'string', 'min:10', 'max:5000'],
            'is_active'     => ['boolean'],
            'remark'        => ['required', 'string', 'min:5', 'max:500'],
            'password'      => ['required', 'string', 'min:1'],
        ]);

        if ($pwdFail = $this->verifyAdminPassword($request, $validated['password'])) {
            return $pwdFail;
        }

        $remark = trim($validated['remark']);
        $actorName = $this->actorDisplayName($request);

        $clause = PlaybookClause::create([
            'clause_code'      => strtoupper(trim($validated['clause_code'])),
            'title'            => trim($validated['title']),
            'category'         => trim($validated['category']),
            'standard_text'    => trim($validated['standard_text']),
            'is_active'        => $validated['is_active'] ?? true,
            'last_edit_remark' => $remark,
            'updated_by'       => (int) $request->get('auth_id'),
            'updated_by_name'  => $actorName,
        ]);

        $this->auditClient->record(
            'playbook_clause_created',
            (int) $clause->id,
            $request,
            [],
            [
                'clause_code'       => $clause->clause_code,
                'title'             => $clause->title,
                'category'          => $clause->category,
                'standard_text'     => $clause->standard_text,
                'is_active'         => (bool) $clause->is_active,
                'remark'            => $remark,
                'password_verified' => true,
            ]
        );

        app(RealtimeEventPublisher::class)->publish('playbook', 'created', (int) $clause->id, null, (int) $request->get('auth_id'));

        return response()->json(['data' => $clause], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->guardAdmin($request)) {
            return $denied;
        }

        $clause = PlaybookClause::findOrFail($id);

        $validated = $request->validate([
            'title'         => ['required', 'string', 'max:150'],
            'category'      => ['required', 'string', 'max:100'],
            'standard_text' => ['required', 'string', 'min:10', 'max:5000'],
            'is_active'     => ['boolean'],
            'remark'        => ['required', 'string', 'min:5', 'max:500'],
            'password'      => ['required', 'string', 'min:1'],
        ]);

        if ($pwdFail = $this->verifyAdminPassword($request, $validated['password'])) {
            return $pwdFail;
        }

        $oldData = [
            'clause_code'   => $clause->clause_code,
            'title'         => $clause->title,
            'category'      => $clause->category,
            'standard_text' => $clause->standard_text,
            'is_active'     => (bool) $clause->is_active,
        ];

        $newTitle = trim($validated['title']);
        $newCategory = trim($validated['category']);
        $newText = trim($validated['standard_text']);
        $newActive = $validated['is_active'] ?? (bool) $clause->is_active;
        $remark = trim($validated['remark']);

        $needsReindex = $newTitle !== $clause->title
            || $newText !== $clause->standard_text
            || $newActive !== (bool) $clause->is_active;

        $clause->update([
            'title'            => $newTitle,
            'category'         => $newCategory,
            'standard_text'    => $newText,
            'is_active'        => $newActive,
            'last_edit_remark' => $remark,
            'updated_by'       => (int) $request->get('auth_id'),
            'updated_by_name'  => $this->actorDisplayName($request),
        ]);

        if ($needsReindex) {
            Embedding::where('entity_type', 'playbook_clause')
                ->where('entity_id', $clause->id)
                ->delete();
        }

        $this->auditClient->record(
            'playbook_clause_updated',
            (int) $clause->id,
            $request,
            $oldData,
            [
                'clause_code'       => $clause->clause_code,
                'title'             => $clause->title,
                'category'          => $clause->category,
                'standard_text'     => $clause->standard_text,
                'is_active'         => (bool) $clause->is_active,
                'remark'            => $remark,
                'password_verified' => true,
            ]
        );

        app(RealtimeEventPublisher::class)->publish('playbook', 'updated', (int) $clause->id, null, (int) $request->get('auth_id'));

        return response()->json(['data' => $clause->refresh()]);
    }

    private function guardAdmin(Request $request): ?JsonResponse
    {
        $role = (string) $request->get('auth_role', '');
        if (!in_array($role, ['Admin', 'Super Admin'], true)) {
            return response()->json([
                'message' => 'Forbidden. Only Admin or Super Admin can manage playbook clauses.',
            ], 403);
        }

        return null;
    }

    private function verifyAdminPassword(Request $request, string $password): ?JsonResponse
    {
        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');
        $res = $this->authService->verifyPassword($password, $token, $sessionId);

        if (!$res['ok']) {
            return response()->json(['message' => $res['message']], $res['status']);
        }

        return null;
    }

    private function actorDisplayName(Request $request): string
    {
        $user = (array) ($request->get('auth_user') ?? []);
        $full = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
        return $full !== '' ? $full : (string) ($user['email'] ?? 'Admin User');
    }
}
