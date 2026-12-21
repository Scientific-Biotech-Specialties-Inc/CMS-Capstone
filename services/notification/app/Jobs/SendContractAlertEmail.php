<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\ContractAlertMail;
use App\Models\EmailPreference;
use App\Models\EmailSendLog;
use App\Models\SystemConfiguration;
use App\Services\AuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class SendContractAlertEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(
        public int $notificationId,
        public ?int $contractId,
        public string $targetRoles,
        public ?int $targetUserId,
        public string $messageText,
        public string $notificationType,
        public string $dispatchedAtIso,
    ) {}

    public function handle(AuthService $authService): void
    {
        $sysConfig = SystemConfiguration::first();
        if ($sysConfig && (!$sysConfig->email_notifs_enabled || !$sysConfig->approval_alerts)) {
            return;
        }

        $recipients = $this->resolveRecipients($authService);
        if ($recipients === []) {
            return;
        }

        $subject = ContractAlertMail::subjectForType($this->notificationType);
        $cutoff = Carbon::parse($this->dispatchedAtIso)->subSeconds(5);

        foreach ($recipients as $userInfo) {
            $userId = (int) ($userInfo['id'] ?? 0);
            $email = trim((string) ($userInfo['email'] ?? ''));
            if ($userId <= 0 || $email === '') {
                continue;
            }

            // Only email active accounts (users who changed their temporary password).
            if (array_key_exists('is_active', $userInfo) && !$userInfo['is_active']) {
                continue;
            }

            $role = $userInfo['role'] ?? null;
            $department = $userInfo['department'] ?? null;
            if ($role === 'Manager' && $department !== 'Sales & Marketing') {
                continue;
            }

            $pref = EmailPreference::where('user_id', $userId)->first();
            if ($pref && !$pref->email_notifications_enabled) {
                continue;
            }

            $alreadySentForCycle = EmailSendLog::where('notification_id', $this->notificationId)
                ->where('user_id', $userId)
                ->where('subject', $subject)
                ->where('status', 'sent')
                ->where('sent_at', '>=', $cutoff)
                ->exists();

            if ($alreadySentForCycle) {
                continue;
            }

            $recipientName = trim(($userInfo['first_name'] ?? '') . ' ' . ($userInfo['last_name'] ?? '')) ?: 'User';

            try {
                Mail::to($email)->send(new ContractAlertMail(
                    $recipientName,
                    $this->messageText,
                    $this->notificationType,
                    $this->contractId,
                    $role
                ));

                EmailSendLog::create([
                    'notification_id' => $this->notificationId,
                    'user_id'         => $userId,
                    'recipient_email' => $email,
                    'subject'         => $subject,
                    'status'          => 'sent',
                    'error_message'   => null,
                    'sent_at'         => now(),
                ]);
            } catch (\Throwable $e) {
                Log::error('Failed to send contract alert email', [
                    'user_id'         => $userId,
                    'notification_id' => $this->notificationId,
                    'type'            => $this->notificationType,
                    'error'           => $e->getMessage(),
                ]);

                EmailSendLog::create([
                    'notification_id' => $this->notificationId,
                    'user_id'         => $userId,
                    'recipient_email' => $email,
                    'subject'         => $subject,
                    'status'          => 'failed',
                    'error_message'   => $e->getMessage(),
                    'sent_at'         => null,
                ]);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveRecipients(AuthService $authService): array
    {
        if ($this->targetUserId !== null) {
            $user = $authService->getUserInfo($this->targetUserId);
            return $user ? [$user] : [];
        }

        $roles = array_values(array_filter(array_map('trim', explode(',', $this->targetRoles))));
        if ($roles === []) {
            return [];
        }

        // AuthService::getUsersByRoles only returns active users (is_active = true).
        return $authService->getUsersByRoles($roles);
    }
}
