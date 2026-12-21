<?php

use App\Http\Controllers\ContractController;
use App\Http\Controllers\LookupController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('/integrations/v1')->middleware('throttle:60,1')->group(function () {
    Route::get('/products', [\App\Http\Controllers\Api\V1\IntegrationProductController::class, 'index']);
    Route::post('/prs/closing-outcomes', \App\Http\Controllers\Api\V1\PrsClosingOutcomeController::class);
    Route::post('/prs/contract-status', \App\Http\Controllers\Api\V1\PrsClosingOutcomeController::class);

    Route::prefix('/prs')->middleware('prs.auth:strict')->group(function () {
        Route::get('/ping', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'ping']);
        Route::get('/products', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'products']);
        Route::post('/products/sync', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'syncProducts']);
        Route::get('/institutions', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'institutions']);
        Route::get('/locations', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'locations']);
        Route::post('/institutions/sync', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'syncInstitutions']);
    });

    Route::prefix('/ts')->group(function () {
        Route::get('/ping', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'ping']);
        Route::get('/sync', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'sync']);
        Route::get('/equipment', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'equipment']);
        Route::get('/equipment/{equipmentUid}', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'showEquipment']);
        Route::get('/customers', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'customers']);
        Route::get('/customers/{customerUid}', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'showCustomer']);
        Route::get('/vendors', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'customers']);
        Route::post('/webhook', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'receiveWebhook']);
        Route::post('/events', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'receiveWebhook']);
    });
});

Route::middleware(['auth.internal'])->group(function () {
    Route::get('/products', [\App\Http\Controllers\Api\V1\IntegrationProductController::class, 'listForUi'])
        ->middleware('permission:cms.contracts.view|cms.contracts.create');
    Route::get('/products/{product}', [\App\Http\Controllers\Api\V1\IntegrationProductController::class, 'show'])
        ->middleware('permission:cms.contracts.create');
    Route::middleware('role:Admin')->group(function () {
        Route::post('/integrations/v1/products', [\App\Http\Controllers\Api\V1\IntegrationProductController::class, 'store']);
        Route::patch('/integrations/v1/products/{product}', [\App\Http\Controllers\Api\V1\IntegrationProductController::class, 'update']);
        Route::post('/integrations/v1/prs/products/pull', [\App\Http\Controllers\Api\V1\PrsIntegrationController::class, 'pullProducts']);
    });

    Route::middleware('role:Admin,Super Admin')->prefix('/admin/backups')->group(function () {
        Route::get('/', [\App\Http\Controllers\DatabaseBackupController::class, 'index']);
        Route::put('/settings', [\App\Http\Controllers\DatabaseBackupController::class, 'updateSettings']);
        Route::post('/run', [\App\Http\Controllers\DatabaseBackupController::class, 'runNow']);
        Route::get('/{id}/download', [\App\Http\Controllers\DatabaseBackupController::class, 'download']);
        Route::delete('/{id}', [\App\Http\Controllers\DatabaseBackupController::class, 'destroy']);
    });

    Route::get('/lookups/{type}', [LookupController::class, 'show']);

    Route::get('/me/ai-permissions', [\App\Http\Controllers\RoleAiPermissionController::class, 'me']);
    Route::middleware('role:Admin,Super Admin')->group(function () {
        Route::get('/roles/ai-permissions', [\App\Http\Controllers\RoleAiPermissionController::class, 'index']);
        Route::put('/roles/{roleName}/ai-permissions', [\App\Http\Controllers\RoleAiPermissionController::class, 'update'])
            ->where('roleName', '.+');
    });
    
    Route::get('/dashboard',           [ContractController::class, 'dashboardSummary']);
    // Contracts REST endpoints
    Route::get('/contracts', [\App\Http\Controllers\ContractController::class, 'index'])
        ->middleware('permission:cms.contracts.view');
    Route::post('/contracts', [\App\Http\Controllers\ContractController::class, 'store'])
        ->middleware('permission:cms.contracts.create');
    Route::put('/contracts/{id}', [\App\Http\Controllers\ContractController::class, 'update'])
        ->middleware('permission:cms.contracts.edit');
    Route::post('/contracts/{id}/draft-document', [\App\Http\Controllers\ContractController::class, 'attachDraftDocument'])
        ->middleware('permission:cms.contracts.create|cms.contracts.edit');
    Route::post('/contracts/{id}/submit-draft', [\App\Http\Controllers\ContractController::class, 'submitDraft'])
        ->middleware('permission:cms.contracts.create|cms.contracts.edit');
    Route::delete('/contracts/{id}', [\App\Http\Controllers\ContractController::class, 'destroy'])
        ->middleware('permission:cms.contracts.delete');
    Route::get('/contract-requests',  [ContractController::class, 'indexRequests']);

    Route::get('/contracts/{id}',    [ContractController::class, 'show'])
        ->middleware('permission:cms.contracts.view');
    Route::patch('/contracts/{id}/status', [ContractController::class, 'updateStatus'])
        ->middleware('permission:cms.contracts.approve');
    Route::get('/contracts/{id}/execution', [\App\Http\Controllers\ContractExecutionController::class, 'show'])
        ->middleware('permission:cms.contracts.view');
    Route::post('/contracts/{id}/execution', [\App\Http\Controllers\ContractExecutionController::class, 'store'])
        ->middleware(['permission:cms.contracts.view', 'throttle:20,1']);
    Route::post('/contracts/{id}/notify-manager', [ContractController::class, 'notifyManager'])
        ->middleware('permission:cms.contracts.view');
    // Phase 7 (decision #13): canonical generalized nudge — notifies the
    // role(s) currently responsible. /notify-manager above stays as an
    // alias to the same behavior so cached callers don't break.
    Route::post('/contracts/{id}/notify-step', [ContractController::class, 'notifyResponsibleRole'])
        ->middleware('permission:cms.contracts.view');

    // US-023: High-Risk Contract Approval Gate
    Route::get('/contracts/{id}/high-risk-approval', [\App\Http\Controllers\ContractApprovalController::class, 'show'])
        ->middleware('permission:cms.contracts.view');
    Route::post('/contracts/{id}/high-risk-approval', [\App\Http\Controllers\ContractApprovalController::class, 'store'])
        ->middleware('permission:cms.contracts.approve');

    Route::post('/admin/users', [\App\Http\Controllers\AdminUserProxyController::class, 'store'])
        ->middleware('permission:cms.users.create');

    // Aggregated Audit Logs Route
    Route::get('/audit-logs', [\App\Http\Controllers\AuditLogController::class, 'index'])
        ->middleware('permission:cms.audit.view|cms.users.view');

    // Document Upload Route
    Route::post('/documents/upload', \App\Http\Controllers\Api\V1\Documents\UploadController::class)
        ->middleware(['permission:cms.contracts.create', 'throttle:10,1']);

    // Document Retrieve Route
    Route::get('/documents/{id}', [\App\Http\Controllers\Api\V1\Documents\DownloadController::class, 'metadata'])
        ->middleware('permission:cms.contracts.view');
    Route::get('/documents/{id}/file', [\App\Http\Controllers\Api\V1\Documents\DownloadController::class, 'show'])
        ->middleware('permission:cms.contracts.view');
    Route::get('/documents/{id}/verify', [\App\Http\Controllers\Api\V1\Documents\DownloadController::class, 'verify'])
        ->middleware('permission:cms.contracts.view');
    Route::get('/documents/{id}/editor-source', [\App\Http\Controllers\Api\V1\Documents\DownloadController::class, 'editorSource'])
        ->middleware('permission:cms.contracts.view');
    Route::get('/documents/{id}/presigned-url', [\App\Http\Controllers\Api\V1\Documents\DownloadController::class, 'presignedUrl'])
        ->middleware('permission:cms.contracts.view');

    // Contract Amendments Routes
    Route::apiResource('contract-amendments', \App\Http\Controllers\ContractAmendmentController::class);
    Route::patch('contract-amendments/{id}/status', [\App\Http\Controllers\ContractAmendmentController::class, 'updateStatus'])
        ->middleware('permission:cms.contracts.approve');
    Route::get('contracts/{id}/versions', [\App\Http\Controllers\ContractAmendmentController::class, 'versionHistory'])
        ->middleware('permission:cms.contracts.view');

    Route::middleware('role:Admin,Super Admin')->prefix('workflows/coverage')->group(function () {
        Route::get('/stuck-tasks',                 [\App\Http\Controllers\ApprovalCoverageController::class, 'stuckTasks']);
        Route::get('/users',                       [\App\Http\Controllers\ApprovalCoverageController::class, 'users']);
        Route::get('/fallbacks',                   [\App\Http\Controllers\ApprovalCoverageController::class, 'fallbacks']);
        Route::put('/fallbacks/{authRoleId}',      [\App\Http\Controllers\ApprovalCoverageController::class, 'upsertFallback']);
        Route::delete('/fallbacks/{authRoleId}',   [\App\Http\Controllers\ApprovalCoverageController::class, 'destroyFallback']);
        Route::post('/proxy-delegation',           [\App\Http\Controllers\ApprovalCoverageController::class, 'createProxyDelegation']);
    });

    // Dynamic Approval Workflow Engine — Workflow Builder (Phase 4).
    // Admin-only, matching the existing CMS Roles & Permissions admin page.
    Route::middleware('role:Admin,Super Admin')->prefix('workflows')->group(function () {
        Route::post('/verify-edit-password',                      [\App\Http\Controllers\WorkflowController::class, 'verifyEditPassword']);
        Route::get('/contract-types',                             [\App\Http\Controllers\WorkflowController::class, 'contractTypes']);
        Route::post('/contract-types',                            [\App\Http\Controllers\WorkflowController::class, 'storeContractType']);
        Route::get('/contract-types/{id}/affected-contracts',     [\App\Http\Controllers\WorkflowController::class, 'affectedContracts']);
        Route::post('/contract-types/{id}/reactivate',            [\App\Http\Controllers\WorkflowController::class, 'reactivateContractType']);
        Route::delete('/contract-types/{id}',                     [\App\Http\Controllers\WorkflowController::class, 'destroyContractType']);
        Route::get('/assignable-roles',                           [\App\Http\Controllers\WorkflowController::class, 'assignableRoles']);
        Route::get('/{id}',                                       [\App\Http\Controllers\WorkflowController::class, 'show']);
        Route::post('/',                                          [\App\Http\Controllers\WorkflowController::class, 'store']);
        Route::put('/{id}',                                       [\App\Http\Controllers\WorkflowController::class, 'update']);
        Route::post('/{id}/duplicate',                            [\App\Http\Controllers\WorkflowController::class, 'duplicate']);
        Route::post('/{id}/deactivate',                           [\App\Http\Controllers\WorkflowController::class, 'deactivate']);
        Route::delete('/{id}',                                    [\App\Http\Controllers\WorkflowController::class, 'destroy']);
    });

    // Dynamic Approval Workflow Engine — runtime (Phase 5). Any
    // authenticated user may call these; eligibility to act on a given
    // task is checked at the service layer (must currently hold the
    // task's role), not via a blanket permission here.
    Route::get('/contracts/{id}/approval-progress', [\App\Http\Controllers\ApprovalEngineController::class, 'progress'])
        ->middleware('permission:cms.contracts.view');
    Route::post('/contracts/{id}/approval-tasks/{taskId}/decision', [\App\Http\Controllers\ApprovalEngineController::class, 'decide'])
        ->middleware('permission:cms.contracts.view|cms.contracts.approve');
    Route::post('/contracts/{id}/approval-restart', [\App\Http\Controllers\ApprovalEngineController::class, 'restart'])
        ->middleware('role:Admin,Super Admin');
    Route::post('/contracts/{id}/approval-tasks/{taskId}/escalate', [\App\Http\Controllers\ApprovalCoverageController::class, 'escalate'])
        ->middleware('permission:cms.contracts.view');
    Route::post('/contracts/{id}/approval-tasks/{taskId}/reassign', [\App\Http\Controllers\ApprovalCoverageController::class, 'reassign'])
        ->middleware('role:Admin,Super Admin');
    Route::post('/contracts/{id}/approval-tasks/{taskId}/override', [\App\Http\Controllers\ApprovalCoverageController::class, 'override'])
        ->middleware('role:Admin,Super Admin,CEO');

});

// Internal webhook for login/logout events from auth-service
Route::post('/internal/audit-event', [\App\Http\Controllers\InternalAuditController::class, 'receive']);

// Internal service-to-service reads for ai-service's RAG risk-assessment pipeline (Feature 1).
Route::middleware(['internal.secret'])->group(function () {
    Route::get('/internal/contracts/{contractId}/documents', [\App\Http\Controllers\Api\V1\Documents\InternalDocumentController::class, 'listForContract']);
    Route::get('/internal/documents/{id}', [\App\Http\Controllers\Api\V1\Documents\InternalDocumentController::class, 'show']);
    Route::get('/internal/documents/{id}/file', [\App\Http\Controllers\Api\V1\Documents\InternalDocumentController::class, 'file']);
    Route::get('/internal/contracts/by-ids', [\App\Http\Controllers\Api\V1\Internal\InternalVendorContractsController::class, 'byIds']);
    Route::get('/internal/contracts/{id}/owner', function (string $id) {
        $contract = \App\Models\Contract::where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->first();
        if (!$contract) {
            return response()->json(['message' => 'Contract not found.'], 404);
        }
        return response()->json([
            'contract_id'   => $contract->contract_id,
            'contract_code' => $contract->contract_code,
            'created_by'    => $contract->created_by,
        ]);
    });

    Route::post('/internal/contracts/resolve-batch', function (\Illuminate\Http\Request $request) {
        $rawIds = (array) ($request->input('ids') ?? []);
        $numericIds = array_map('intval', array_filter($rawIds, 'is_numeric'));
        $stringCodes = array_filter($rawIds, fn ($v) => !is_numeric($v));

        $query = \App\Models\Contract::query();
        $query->where(function ($q) use ($numericIds, $stringCodes) {
            if (!empty($numericIds)) {
                $q->orWhereIn('contract_id', $numericIds);
            }
            if (!empty($stringCodes)) {
                $q->orWhereIn('contract_code', $stringCodes);
            }
        });

        $contracts = $query->get(['contract_id', 'contract_code', 'created_by']);

        return response()->json([
            'data' => $contracts->map(fn ($c) => [
                'contract_id'   => $c->contract_id,
                'contract_code' => $c->contract_code,
                'created_by'    => $c->created_by,
            ])->values(),
        ]);
    });

    // Feature 4: Analytics — descriptive/diagnostic metrics snapshot for analytics-service.
    Route::get('/internal/metrics/contracts', [\App\Http\Controllers\Api\V1\Internal\InternalMetricsController::class, 'contracts']);
    Route::get('/internal/metrics/contracts/by-segment', [\App\Http\Controllers\Api\V1\Internal\InternalMetricsController::class, 'contractsBySegment']);
    Route::get('/internal/contracts/category-exemplars', [\App\Http\Controllers\Api\V1\Internal\InternalMetricsController::class, 'categoryExemplars']);

    // SERMS Integration (1.1): Active contracts for searchable dropdown & burn-rate margin lookups.
    // Exposed at /active (routed via Nginx /api/contract/active) and /internal/contracts/active.
    Route::get('/active', \App\Http\Controllers\Api\V1\Internal\ActiveContractsController::class);
    Route::get('/internal/contracts/active', \App\Http\Controllers\Api\V1\Internal\ActiveContractsController::class);

    // SERMS Integration (1.3): Create a Contract Request from recurring SERMS expense history.
    Route::post('/internal/contract-requests/from-serms', \App\Http\Controllers\Api\V1\Internal\RecurringExpenseContractRequestController::class);

    // Internal aliases for TS sync (matches internal service secret middleware).
    Route::get('/internal/ts/sync', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'sync']);
    Route::get('/internal/ts/equipment', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'equipment']);
    Route::get('/internal/ts/customers', [\App\Http\Controllers\Api\V1\TsIntegrationController::class, 'customers']);
});
