<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CMS Contract Notification</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
</head>
<body style="margin: 0; padding: 0; background-color: #F8F9FA; font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
    @php
        $isAction = in_array($notificationType, ['manager_approval_request', 'approval_step_nudge', 'sales_marketing_review', 'amendment_submitted'], true)
            || str_starts_with($notificationType, 'execution_confirmation_');
        $badgeText = $isAction ? 'Action Required' : 'Status Update';
        $rolePrefix = match ($userRole) {
            'Admin', 'Super Admin', 'CEO' => 'admin',
            'Manager' => 'manager',
            default => 'sales',
        };
        $baseFrontend = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $portalUrl = $contractId
            ? "{$baseFrontend}/cms/{$rolePrefix}/contracts/{$contractId}"
            : "{$baseFrontend}/cms/{$rolePrefix}/contracts";
    @endphp
    <table border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #F8F9FA;">
        <tr>
            <td align="center" style="padding: 32px 16px;">
                <table border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 600px; background-color: #FFFFFF; border-radius: 12px; overflow: hidden; border: 1px solid #E2E8F0;">
                    <tr>
                        <td height="4" style="background-color: #2E85D8; line-height: 4px; font-size: 4px;">&nbsp;</td>
                    </tr>
                    <tr>
                        <td style="padding: 24px 32px; background-color: #252578;">
                            <table border="0" cellpadding="0" cellspacing="0" width="100%">
                                <tr>
                                    <td style="font-size: 18px; font-weight: 700; color: #FFFFFF;">
                                        CMS <span style="font-weight: 400; color: rgba(255,255,255,0.75);">SBSI</span>
                                    </td>
                                    <td align="right">
                                        <span style="font-size: 11px; font-weight: 600; color: #FFFFFF; background-color: #3A3A85; padding: 6px 12px; border-radius: 999px; border: 1px solid #4E4E91;">
                                            {{ $badgeText }}
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 32px;">
                            <h1 style="font-size: 20px; font-weight: 700; color: #252578; margin: 0 0 8px 0;">
                                Hello, {{ $recipientName }}!
                            </h1>
                            <p style="font-size: 14px; color: #475569; line-height: 1.6; margin: 0 0 24px 0;">
                                Here is an update from the Contract Management System:
                            </p>

                            <table border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #EFF6FF; border-left: 4px solid #2E85D8; border-radius: 8px; margin-bottom: 24px;">
                                <tr>
                                    <td style="padding: 16px 20px; font-size: 14px; line-height: 1.6; color: #1E293B; font-weight: 500;">
                                        {{ $messageText }}
                                    </td>
                                </tr>
                            </table>

                            @if($contractId)
                            <p style="font-size: 13px; color: #64748B; margin: 0 0 24px 0;">
                                Reference Contract ID: <strong style="color: #252578;">#{{ $contractId }}</strong>
                            </p>
                            @endif

                            <table border="0" cellpadding="0" cellspacing="0" width="100%">
                                <tr>
                                    <td align="center" style="padding-top: 8px;">
                                        <a href="{{ $portalUrl }}"
                                           style="display: inline-block; background-color: #252578; color: #FFFFFF; text-decoration: none; padding: 12px 28px; border-radius: 8px; font-size: 13px; font-weight: 600;">
                                            View Contract in CMS &rarr;
                                        </a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 20px 32px; background-color: #F8F9FA; border-top: 1px solid #E2E8F0; text-align: center;">
                            <p style="margin: 0; font-size: 11px; color: #8D8B8F;">
                                Automated notification from SBSI Contract Management System. Please do not reply directly to this email.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
