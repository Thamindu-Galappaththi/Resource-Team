<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $notice['subject'] }}</title>
</head>
<body style="margin:0;padding:0;background:#0f172a;font-family:Inter,Segoe UI,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5;color:#4b5563;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#0f172a;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;">
                    @include('emails.partials.brand-header')
                    <tr>
                        <td style="padding:24px;">
                            <p style="margin:0 0 6px;color:#0b3d91;font-size:11px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;">{{ $notice['kind'] }} reservation</p>
                            <h1 style="margin:0 0 10px;color:#111827;font-size:18px;line-height:1.35;font-weight:700;">Hello{{ ! empty($user->name) ? ', '.$user->name : '' }}</h1>
                            <p style="margin:0 0 16px;color:#4b5563;font-size:14px;line-height:1.5;">{{ $notice['headline'] }}</p>
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 16px;background:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;">
                                <tr>
                                    <td style="padding:8px 14px;color:#6b7280;font-size:12px;">Status</td>
                                    <td style="padding:8px 14px;color:#111827;font-size:13px;font-weight:700;text-align:right;">{{ $notice['statusLabel'] }}</td>
                                </tr>
                                @foreach($notice['details'] as $label => $value)
                                    <tr>
                                        <td style="padding:8px 14px;border-top:1px solid #e5e7eb;color:#6b7280;font-size:12px;">{{ $label }}</td>
                                        <td style="padding:8px 14px;border-top:1px solid #e5e7eb;color:#111827;font-size:13px;font-weight:600;text-align:right;">{{ $value }}</td>
                                    </tr>
                                @endforeach
                            </table>
                            @if(! empty($notice['note']))
                                <p style="margin:0 0 16px;color:#374151;font-size:13px;line-height:1.5;"><strong>Note:</strong> {{ $notice['note'] }}</p>
                            @endif
                            <p style="margin:0 0 8px;text-align:center;">
                                <a href="{{ $notice['url'] }}" style="display:inline-block;background:#0b3d91;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:10px 20px;border-radius:8px;">View reservation</a>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:12px 24px 18px;border-top:1px solid #e5e7eb;color:#9ca3af;font-size:11px;text-align:center;">
                            Nebula Institute of Technology · SLT Mobitel<br>
                            This message was sent from nebula-systems@slt.com.lk
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
