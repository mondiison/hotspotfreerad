<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }}</title>
</head>
<body style="margin:0; padding:0; background-color:#f4f4f5; font-family: Arial, Helvetica, sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5; padding:24px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:420px; background-color:#ffffff; border-radius:8px; overflow:hidden;">
                    <tr>
                        <td style="background-color:#18181b; padding:20px 24px;">
                            <span style="color:#ffffff; font-size:16px; font-weight:600;">{{ config('app.name') }}</span>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px 24px;">
                            <h1 style="margin:0 0 12px; font-size:18px; color:#18181b;">Your verification code</h1>
                            <p style="margin:0 0 20px; font-size:14px; line-height:22px; color:#52525b;">
                                Enter this code in the app to continue. It expires in 10 minutes.
                            </p>
                            <div style="text-align:center; padding:16px; background-color:#f4f4f5; border-radius:6px; font-size:28px; font-weight:700; letter-spacing:6px; color:#18181b;">
                                {{ $code }}
                            </div>
                            <p style="margin:20px 0 0; font-size:12px; color:#a1a1aa;">
                                If you didn't request this, you can safely ignore this email.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
