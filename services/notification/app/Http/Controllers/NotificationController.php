<?php

namespace App\Http\Controllers;

use App\Jobs\SendBroadcastExpiryEmails;
use App\Jobs\SendContractAlertEmail;
use App\Jobs\SendContractExpiryEmail;
use App\Models\Notification;
use App\Models\NotificationRead;
use App\Services\NotificationAudienceMatcher;
use App\Services\NotificationEventBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationEventBroker $eventBroker,
        private readonly NotificationAudienceMatcher $audienceMatcher,
    ) {
    }
    /**
     * POST /internal/push — called by other services (contract-management scheduler).
     * Protected by X-Internal-Secret middleware.
     */
    public function push(Request $request)
    {
        // php artisan serve (PHP built-in server) does not always parse JSON request
        // bodies automatically. Read php://input directly and merge into request.
        if (empty($request->all())) {
            $raw = file_get_contents('php://input');
            if ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $request->merge($decoded);
                }
            }
        }

        $validator = Validator::make($request->all(), [
            'contract_id'       => 'nullable|integer',
            'notification_type' => 'required|string|max:50',
            'target_roles'      => 'required|string|max:255',
            'message'           => 'required|string',
            'target_user_id'    => 'nullable|integer',
            'skip_email'        => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        $notification = Notification::where('contract_id', $data['contract_id'] ?? null)
            ->where('notification_type', $data['notification_type'])
            ->where('target_user_id', $data['target_user_id'] ?? null)
            ->first();

        $shouldBroadcast = false;

        if ($notification) {
            $notification->wasRecentlyCreated = false;

            // If the message has changed (e.g. from Approved to Rejected),
            // OR it is a manual 'manager_approval_request' ping,
            // OR it is a manual 'contract_status_updated' action (Approve/Reject),
            // OR the last notification was sent 7+ days ago,
            // treat it as a new notification by updating the timestamp and resetting read state.
            $alwaysBroadcast = [
                'manager_approval_request',
                'approval_step_nudge',
                'contract_status_updated',
                'amendment_submitted',
                'amendment_approved',
                'amendment_rejected',
                'serms_contract_draft',
                'serms_reimbursement_synced',
                'prs_products_synced',
                'prs_draft_created',
                'prs_status_updated',
                'ts_event_received',
            ];

            if ($notification->message !== $data['message'] || in_array($data['notification_type'], $alwaysBroadcast, true) || ($notification->notification_date && now()->diffInDays($notification->notification_date) >= 7)) {
                $notification->update([
                    'message'           => $data['message'],
                    'notification_date' => now(),
                    'is_read'           => false,
                ]);

                // Delete reads records to reset unread state for all users
                NotificationRead::where('notification_id', $notification->notification_id)->delete();
                $shouldBroadcast = true;
            }
        } else {
            $notification = Notification::create([
                'contract_id'       => $data['contract_id'] ?? null,
                'notification_type' => $data['notification_type'],
                'target_user_id'    => $data['target_user_id'] ?? null,
                'target_roles'      => $data['target_roles'],
                'message'           => $data['message'],
                'notification_date' => now(),
                'is_read'           => false,
            ]);
            $notification->wasRecentlyCreated = true;
            $shouldBroadcast = true;
        }

        if ($shouldBroadcast) {
            $this->eventBroker->publish($this->audienceMatcher->formatForBroadcast($notification));
            $this->eventBroker->publishDomainEvent([
                'resource'    => $this->domainResourceForNotificationType((string) $notification->notification_type),
                'action'      => (string) $notification->notification_type,
                'entity_id'   => $notification->contract_id,
                'contract_id' => $notification->contract_id,
            ]);
        }

        $type = (string) $notification->notification_type;
        $skipEmail = (bool) ($data['skip_email'] ?? false);
        if (!$skipEmail && str_starts_with($type, 'expiry_')) {
            if ($notification->target_user_id !== null) {
                if ($notification->wasRecentlyCreated) {
                    SendContractExpiryEmail::dispatch(
                        (int) $notification->target_user_id,
                        (int) $notification->notification_id,
                        $notification->contract_id ? (int) $notification->contract_id : null,
                        $notification->message,
                        $type
                    )->onQueue('notification_queue');
                }
            } elseif (
                $notification->wasRecentlyCreated
                || Cache::add("expiry_broadcast_fanout:{$notification->notification_id}", true, now()->addMinutes(5))
            ) {
                // Re-fanout broadcast expiry alerts periodically so newly activated Managers
                // receive existing expiry alerts while EmailSendLog prevents duplicate sends.
                SendBroadcastExpiryEmails::dispatch(
                    $notification->target_roles,
                    (int) $notification->notification_id,
                    $notification->contract_id ? (int) $notification->contract_id : null,
                    $notification->message,
                    $type
                )->onQueue('notification_queue');
            }
        } elseif (!$skipEmail && $shouldBroadcast && $this->shouldDispatchApprovalAlertEmail($type)) {
            SendContractAlertEmail::dispatch(
                (int) $notification->notification_id,
                $notification->contract_id ? (int) $notification->contract_id : null,
                (string) $notification->target_roles,
                $notification->target_user_id !== null ? (int) $notification->target_user_id : null,
                (string) $notification->message,
                $type,
                ($notification->notification_date ?? now())->toISOString(),
            )->onQueue('notification_queue');
        }

        $status = $notification->wasRecentlyCreated ? 201 : 200;
        return response()->json(['data' => $notification], $status);
    }

    private function shouldDispatchApprovalAlertEmail(string $notificationType): bool
    {
        if (str_starts_with($notificationType, 'execution_confirmation_')) {
            return true;
        }

        return in_array($notificationType, [
            'manager_approval_request',
            'approval_step_nudge',
            'sales_marketing_review',
            'contract_status_updated',
            'amendment_submitted',
            'amendment_approved',
            'amendment_rejected',
        ], true);
    }

    /**
     * GET /notifications — returns notifications for the authenticated user's role.
     */
    public function index(Request $request)
    {
        $userId   = (int) $request->input('auth_id');
        $userRole = (string) $request->input('auth_role');

        if (!$this->audienceMatcher->isUserAlertsEnabled($userId)) {
            return response()->json(['data' => []]);
        }

        // Get notifications targeting this user's role; for user-scoped ones also match auth_id
        $notifications = Notification::orderByDesc('notification_date')->get()
            ->filter(fn (Notification $n) => $this->audienceMatcher->matches($n, $userRole, $userId))
            ->values();

        // Load per-user read state
        $notifIds = $notifications->pluck('notification_id')->all();
        $reads = NotificationRead::where('user_id', $userId)
            ->whereIn('notification_id', $notifIds)
            ->get()
            ->keyBy('notification_id');

        $result = $notifications->filter(function (Notification $n) use ($reads) {
            $read = $reads->get($n->notification_id);
            return !($read?->is_deleted ?? false);
        })->map(function (Notification $n) use ($reads) {
            return $this->audienceMatcher->formatForClient($n, $reads->get($n->notification_id));
        })->values();

        return response()->json(['data' => $result]);
    }

    /**
     * PATCH /notifications/{id}/read — mark one notification as read.
     */
    public function markRead(Request $request, $id)
    {
        $userId = $request->input('auth_id');

        $notification = Notification::find($id);
        if (!$notification) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        NotificationRead::updateOrCreate(
            ['notification_id' => $id, 'user_id' => $userId],
            ['is_read' => true]
        );

        return response()->json(['message' => 'Marked as read.']);
    }

    /**
     * PATCH /notifications/read-all — mark all unread notifications as read for the user.
     */
    public function markAllRead(Request $request)
    {
        $userId   = (int) $request->input('auth_id');
        $userRole = (string) $request->input('auth_role');

        $notifIds = Notification::orderByDesc('notification_date')->get()
            ->filter(fn (Notification $n) => $this->audienceMatcher->matches($n, $userRole, $userId))
            ->pluck('notification_id')
            ->all();

        foreach ($notifIds as $notifId) {
            NotificationRead::updateOrCreate(
                ['notification_id' => $notifId, 'user_id' => $userId],
                ['is_read' => true]
            );
        }

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    /**
     * PATCH /notifications/{id}/state — toggle archive or favorite.
     */
    public function updateState(Request $request, $id)
    {
        $userId = $request->input('auth_id');

        $notification = Notification::find($id);
        if (!$notification) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'is_archived' => 'sometimes|boolean',
            'is_favorite' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $read = NotificationRead::firstOrNew(
            ['notification_id' => $id, 'user_id' => $userId]
        );

        if ($request->has('is_archived')) $read->is_archived = $request->boolean('is_archived');
        if ($request->has('is_favorite')) $read->is_favorite = $request->boolean('is_favorite');
        $read->save();

        return response()->json(['message' => 'State updated.']);
    }

    /**
     * DELETE /notifications/{id} — permanently delete a notification for the current user.
     */
    public function destroy(Request $request, $id)
    {
        $userId = $request->input('auth_id');

        $read = NotificationRead::firstOrNew(
            ['notification_id' => $id, 'user_id' => $userId]
        );
        $read->is_deleted = true;
        $read->save();

        return response()->json(['message' => 'Notification permanently deleted.']);
    }

    /**
     * POST /notifications/batch-delete — permanently delete multiple notifications for the current user.
     */
    public function batchDestroy(Request $request)
    {
        $userId = $request->input('auth_id');

        // Bound the payload: prevents unbounded write amplification from a
        // single request. `present` (not `required`) keeps an empty selection
        // behaving as a no-op, which is what the SPA already sends.
        $validator = Validator::make($request->all(), [
            'ids'   => 'present|array|max:100',
            'ids.*' => 'integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $ids = $validator->validated()['ids'];

        foreach ($ids as $id) {
            $read = NotificationRead::firstOrNew(
                ['notification_id' => $id, 'user_id' => $userId]
            );
            $read->is_deleted = true;
            $read->save();
        }

        return response()->json(['message' => 'Selected notifications permanently deleted.']);
    }

    private function domainResourceForNotificationType(string $type): string
    {
        if (str_starts_with($type, 'amendment_')) {
            return 'amendments';
        }
        if ($type === 'new_vendor' || str_contains($type, 'vendor')) {
            return 'vendors';
        }
        if (str_contains($type, 'approval') || str_contains($type, 'nudge') || str_contains($type, 'escalation')) {
            return 'approvals';
        }
        if (str_contains($type, 'execution') || str_contains($type, 'sign') || str_contains($type, 'notariz')) {
            return 'execution';
        }
        if (str_starts_with($type, 'prs_') || str_starts_with($type, 'serms_') || str_starts_with($type, 'ts_') || str_contains($type, 'contract')) {
            return 'contracts';
        }
        return 'system';
    }
}
