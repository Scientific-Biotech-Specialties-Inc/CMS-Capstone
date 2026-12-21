<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;

class AuditLogController extends Controller
{
    /**
     * Display a listing of local CMS audit logs (login/logout events are written
     * via the internal webhook from the auth service).
     */
    public function index(Request $request)
    {
        $token = $request->bearerToken();
        
        // 1. Fetch user profiles from auth service to map user IDs to names, emails, and roles
        $userMap = [];
        $emailMap = [];
        $roleMap = [];
        try {
            $usersResponse = Http::withHeaders([
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $token,
                'X-Internal-Service' => 'contract-management',
            ])->timeout(3)->get(\App\Services\AuthService::resolveAuthBaseUrl() . '/admin/users', [
                'per_page' => 100
            ]);

            if ($usersResponse->successful() && isset($usersResponse->json()['data'])) {
                foreach ($usersResponse->json()['data'] as $u) {
                    $firstName = isset($u['profile']['first_name']) ? $u['profile']['first_name'] : '';
                    $lastName = isset($u['profile']['last_name']) ? $u['profile']['last_name'] : '';
                    $fullName = trim("{$firstName} {$lastName}");
                    $userId = $u['id'];
                    $userMap[$userId] = !empty($fullName) ? $fullName : ($u['email'] ?? 'Sales & Marketing User');
                    $emailMap[$userId] = $u['email'] ?? '';
                    $roleMap[$userId] = isset($u['profile']['role']['name']) ? $u['profile']['role']['name'] : 'Sales & Marketing';
                }
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to fetch user list for audit log mapping: ' . $e->getMessage());
        }

        // 2. Fetch local CMS logs
        $cmsLogsQuery = AuditLog::query()->where(function ($query) {
            $query->whereIn('user_department', ['Sales & Marketing', 'Sales'])
                  ->orWhereNotIn('entity_type', ['Contract', 'Document', 'Supplier', 'BusinessPartner']);
        });
        
        if ($request->has('action') && !empty($request->action)) {
            $actionFilter = $request->action;
            if ($actionFilter === 'Contract Created') {
                $cmsLogsQuery->where('action', 'created')->where('entity_type', 'Contract');
            } elseif ($actionFilter === 'Contract Updated') {
                $cmsLogsQuery->where('action', 'updated')->where('entity_type', 'Contract');
            } elseif ($actionFilter === 'Contract Deleted') {
                $cmsLogsQuery->where('action', 'deleted')->where('entity_type', 'Contract');
            } elseif ($actionFilter === 'Document Uploaded' || $actionFilter === 'document_uploaded') {
                $cmsLogsQuery->where(function($q) {
                    $q->where('action', 'document_uploaded')
                      ->orWhere(function($sq) {
                          $sq->where('action', 'created')->where('entity_type', 'Document');
                      });
                });
            } elseif ($actionFilter === 'Document Deleted' || $actionFilter === 'document_deleted') {
                $cmsLogsQuery->where(function($q) {
                    $q->where('action', 'document_deleted')
                      ->orWhere(function($sq) {
                          $sq->where('action', 'deleted')->where('entity_type', 'Document');
                      });
                });
            } elseif ($actionFilter === 'Partner Added') {
                $cmsLogsQuery->where('action', 'created')->where('entity_type', 'BusinessPartner');
            } elseif ($actionFilter === 'Partner Updated') {
                $cmsLogsQuery->where('action', 'updated')->where('entity_type', 'BusinessPartner');
            } elseif ($actionFilter === 'User Created') {
                $cmsLogsQuery->where('action', 'user_created');
            } elseif ($actionFilter === 'Login' || $actionFilter === 'Login Success') {
                $cmsLogsQuery->where('action', 'Login Success');
            } elseif ($actionFilter === 'Logout') {
                $cmsLogsQuery->where('action', 'Logout');
            } else {
                $cmsLogsQuery->where('action', $actionFilter);
            }
        }
        if ($request->has('date') && !empty($request->date)) {
            $cmsLogsQuery->whereDate('performed_at', $request->date);
        }

        $cmsLogs = $cmsLogsQuery->orderBy('performed_at', 'desc')->limit(150)->get();

        // 3. Normalize local CMS logs
        $merged = [];

        // Process CMS logs
        foreach ($cmsLogs as $log) {
            $userName = $log->user_name ?? ($userMap[$log->user_id] ?? 'Sales & Marketing User');
            $userEmail = $log->user_email ?? ($emailMap[$log->user_id] ?? '');
            $userRole = $log->user_role ?? ($roleMap[$log->user_id] ?? 'Sales & Marketing');

            $new_data = is_array($log->new_data) ? $log->new_data : [];
            $old_data = is_array($log->old_data) ? $log->old_data : [];

            // Normalize action name for frontend
            $action = $log->action;
            if ($log->action === 'created' && $log->entity_type === 'Contract') {
                $action = 'Contract Created';
            } elseif ($log->action === 'updated' && $log->entity_type === 'Contract') {
                $action = 'Contract Updated';
            } elseif ($log->action === 'deleted' && $log->entity_type === 'Contract') {
                $action = 'Contract Deleted';
            } elseif (($log->action === 'document_uploaded' || $log->action === 'created') && $log->entity_type === 'Document') {
                $action = 'Document Uploaded';
            } elseif (($log->action === 'document_deleted' || $log->action === 'deleted') && $log->entity_type === 'Document') {
                $action = 'Document Deleted';
            } elseif ($log->action === 'created' && $log->entity_type === 'BusinessPartner') {
                $action = 'Partner Added';
            } elseif ($log->action === 'updated' && $log->entity_type === 'BusinessPartner') {
                $action = 'Partner Updated';
            } elseif ($log->action === 'deleted' && $log->entity_type === 'BusinessPartner') {
                $action = 'Partner Deleted';
            } elseif ($log->action === 'created' && $log->entity_type === 'Supplier') {
                $action = 'Partner Added';
            } elseif ($log->action === 'updated' && $log->entity_type === 'Supplier') {
                $action = 'Partner Updated';
            } elseif ($log->action === 'deleted' && $log->entity_type === 'Supplier') {
                $action = 'Partner Deleted';
            } elseif ($log->action === 'user_created') {
                $action = 'User Created';
            } elseif ($log->action === 'user_activated' || $log->action === 'user_deactivated') {
                $action = 'User Updated';
            } elseif ($log->action === 'profile_updated') {
                $action = 'User Updated';
            } elseif ($log->action === 'email_preferences_updated') {
                $action = 'Settings Changed';
            } elseif ($log->action === 'playbook_clause_updated') {
                $action = 'Playbook Clause Updated';
            } elseif ($log->action === 'playbook_clause_created') {
                $action = 'Playbook Clause Created';
            }

            $remark = trim((string) ($new_data['edit_remark'] ?? $new_data['reason'] ?? $new_data['remark'] ?? ''));
            $remarkSuffix = $remark !== '' ? " — Remark: \"{$remark}\"" : '';

            $description = '';
            if ($action === 'Contract Created') {
                $description = "Created Contract #{$log->entity_id}";
            } elseif ($action === 'Contract Updated') {
                $description = "Updated Contract #{$log->entity_id}";
            } elseif ($action === 'Contract Deleted') {
                $description = "Deleted Contract #{$log->entity_id}";
            } elseif ($action === 'Document Uploaded') {
                $fileName = $new_data['file_name'] ?? 'Document';
                $description = "Uploaded Document \"{$fileName}\"";
            } elseif ($action === 'Document Deleted') {
                $fileName = $old_data['file_name'] ?? 'Document';
                $description = "Deleted Document \"{$fileName}\"";
            } elseif (in_array($action, ['Partner Added', 'Partner Updated', 'Partner Deleted'])) {
                $entityName = $new_data['partner_name'] ?? $new_data['supplier_name']
                           ?? $old_data['partner_name'] ?? $old_data['supplier_name'] ?? null;
                $entityType = $log->entity_type === 'Supplier' ? 'Supplier' : 'Business Partner';
                $label      = $entityName ? "({$entityName})" : "#{$log->entity_id}";
                $verb       = $action === 'Partner Added' ? 'Created' : ($action === 'Partner Deleted' ? 'Deleted' : 'Updated');
                $description = "{$verb} {$entityType} {$label}";
            } elseif ($action === 'User Created') {
                $email = $new_data['email'] ?? '';
                $description = "Created User account for {$email}";
            } elseif ($log->action === 'user_activated') {
                $email = $new_data['email'] ?? '';
                $description = "Activated User account for {$email}";
            } elseif ($log->action === 'user_deactivated') {
                $email = $new_data['email'] ?? '';
                $description = "Deactivated User account for {$email}";
            } elseif ($log->action === 'profile_updated') {
                $email = $new_data['email'] ?? $userEmail;
                $description = "Updated profile details for {$email}";
            } elseif ($log->action === 'email_preferences_updated') {
                $description = "Updated email notification preferences";
            } elseif ($log->action === 'playbook_clause_updated' || $log->action === 'playbook_clause_created') {
                $code = $new_data['clause_code'] ?? $old_data['clause_code'] ?? "#{$log->entity_id}";
                $title = $new_data['title'] ?? $old_data['title'] ?? '';
                $verb = $log->action === 'playbook_clause_created' ? 'Created' : 'Updated';
                $description = trim("{$verb} playbook clause {$code}" . ($title !== '' ? " ({$title})" : '') . $remarkSuffix);
            } elseif (in_array($log->action, ['workflow_created', 'workflow_updated', 'workflow_activated', 'workflow_deactivated', 'workflow_deleted'], true)) {
                $wfName = $new_data['name'] ?? $old_data['name'] ?? "#{$log->entity_id}";
                $verb = match ($log->action) {
                    'workflow_created'     => 'Created',
                    'workflow_updated'     => 'Updated',
                    'workflow_activated'   => 'Activated',
                    'workflow_deactivated' => 'Deactivated',
                    'workflow_deleted'     => 'Deleted',
                };
                $restartCount = isset($new_data['restarted_contract_ids']) && is_array($new_data['restarted_contract_ids'])
                    ? count($new_data['restarted_contract_ids'])
                    : 0;
                $extra = $restartCount > 0 ? " (restarted {$restartCount} contract" . ($restartCount === 1 ? '' : 's') . ')' : '';
                $description = trim("{$verb} workflow \"{$wfName}\"{$extra}{$remarkSuffix}");
            } elseif (in_array($log->action, ['contract_type_created', 'contract_type_updated', 'contract_type_deleted', 'contract_type_archived'], true)) {
                $catName = $new_data['category_name'] ?? $old_data['category_name'] ?? "#{$log->entity_id}";
                $verb = match ($log->action) {
                    'contract_type_created'  => 'Created',
                    'contract_type_updated'  => 'Updated',
                    'contract_type_deleted'  => 'Deleted',
                    'contract_type_archived' => 'Archived',
                };
                $description = trim("{$verb} contract type \"{$catName}\"{$remarkSuffix}");
            } elseif ($log->action === 'role_ai_permissions_updated') {
                $roleLabel = $new_data['role_name'] ?? (string) $log->entity_id;
                $perms = isset($new_data['permissions']) && is_array($new_data['permissions'])
                    ? implode(', ', $new_data['permissions'])
                    : 'none';
                $permsText = $perms !== '' ? $perms : 'none';
                $description = trim("Updated AI permissions for {$roleLabel} ({$permsText}){$remarkSuffix}");
            } elseif ($log->action === 'backup_settings_updated') {
                $description = trim("Updated database backup settings{$remarkSuffix}");
            } elseif ($log->action === 'database_backup_deleted') {
                $fileName = $old_data['file_name'] ?? "#{$log->entity_id}";
                $description = trim("Deleted database backup \"{$fileName}\"{$remarkSuffix}");
            } elseif (in_array($log->action, ['approval_instance_restarted', 'approval_task_reassigned', 'approval_task_escalated', 'approval_task_admin_override', 'approval_step_nudged', 'role_fallback_updated', 'role_fallback_deleted', 'proxy_delegation_created'], true)) {
                $label = ucfirst(str_replace('_', ' ', strtolower($log->action)));
                $ref = $new_data['role_name'] ?? $old_data['role_name'] ?? "#{$log->entity_id}";
                $description = trim("{$label} ({$ref}){$remarkSuffix}");
            } elseif ($log->action === 'permission_denied') {
                $reqPerm = $new_data['required_permission'] ?? 'N/A';
                $description = "Access Denied: Lacks '{$reqPerm}' permission";
            } elseif (in_array(strtoupper($log->action), [
                'ROLE_CREATED', 'ROLE_UPDATED', 'ROLE_DELETED', 'ROLE_ASSIGNED', 
                'ROLE_PERMISSIONS_UPDATED', 'PERMISSION_ROLES_UPDATED'
            ])) {
                $description = trim(($new_data['message'] ?? (ucfirst(strtolower($log->action)) . " {$log->entity_type}")) . $remarkSuffix);
            } else {
                $base = $new_data['message'] ?? (ucfirst(str_replace('_', ' ', strtolower($log->action))) . " {$log->entity_type}");
                $description = str_contains($base, $remark) && $remark !== '' ? $base : trim($base . $remarkSuffix);
            }

            $performedAtStr = $log->performed_at 
                ? ($log->performed_at instanceof Carbon ? $log->performed_at->toIso8601String() : Carbon::parse($log->performed_at)->toIso8601String())
                : now()->toIso8601String();

            unset($old_data['ip_address'], $new_data['ip_address']);

            $merged[] = [
                'id' => 'cms-' . $log->audit_id,
                'source' => 'cms',
                'user_id' => $log->user_id,
                'user_name' => $userName,
                'user_email' => $userEmail,
                'role' => $userRole,
                'action' => $action,
                'entity_type' => $log->entity_type,
                'description' => $description,
                'old_data' => !empty($old_data) ? $old_data : null,
                'new_data' => !empty($new_data) ? $new_data : null,
                'performed_at' => $performedAtStr,
            ];
        }

        // Search filter on merged logs
        if ($request->has('search') && !empty($request->search)) {
            $search = strtolower(mb_substr((string) $request->search, 0, 255));
            $merged = array_filter($merged, function ($item) use ($search) {
                return str_contains(strtolower($item['user_name'] ?? ''), $search) ||
                       str_contains(strtolower($item['user_email'] ?? ''), $search) ||
                       str_contains(strtolower($item['description'] ?? ''), $search) ||
                       str_contains(strtolower($item['action'] ?? ''), $search) ||
                       str_contains(strtolower($item['role'] ?? ''), $search);
            });
            $merged = array_values($merged);
        }

        // 5. Sort by performed_at descending (default) or ascending when ?sort_dir=asc
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        usort($merged, function ($a, $b) use ($sortDir) {
            return $sortDir === 'asc'
                ? strcmp($a['performed_at'], $b['performed_at'])
                : strcmp($b['performed_at'], $a['performed_at']);
        });

        // 6. Paginate in-memory
        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $total = count($merged);

        $offset = ($page - 1) * $perPage;
        $items = array_slice($merged, $offset, $perPage);

        return response()->json([
            'data' => $items,
            'total' => $total,
            'current_page' => $page,
            'per_page' => $perPage,
            'last_page' => (int) ceil($total / $perPage)
        ]);
    }
}
