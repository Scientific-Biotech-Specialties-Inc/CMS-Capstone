<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

final class ContractAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $messageText,
        public string $notificationType,
        public ?int $contractId,
        public ?string $userRole = null
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: self::subjectForType($this->notificationType),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.contract_alert',
        );
    }

    /**
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }

    public static function subjectForType(string $notificationType): string
    {
        if (str_starts_with($notificationType, 'execution_confirmation_')) {
            return 'CMS Action Required: Execution Submission Awaiting Confirmation';
        }

        return match ($notificationType) {
            'manager_approval_request', 'sales_marketing_review' => 'CMS Approval Required: Contract Waiting for Review',
            'approval_step_nudge' => 'CMS Approval Reminder: Contract Waiting for Your Action',
            'contract_status_updated' => 'CMS Contract Update: Approval Status Changed',
            'amendment_submitted' => 'CMS Amendment Alert: New Amendment Submitted',
            'amendment_approved' => 'CMS Amendment Update: Amendment Approved',
            'amendment_rejected' => 'CMS Amendment Update: Amendment Rejected',
            default => 'CMS Contract Notification',
        };
    }
}
