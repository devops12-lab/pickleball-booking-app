@php
    $codeLine = null;
    $code = null;

    foreach ($lines as $line) {
        if (preg_match('/\bcode is (\d{6})\b/i', $line, $match) === 1) {
            $code = $match[1];
            $codeLine = $line;
            break;
        }
    }

    $bodyLines = $codeLine === null
        ? $lines
        : array_values(array_filter($lines, fn (string $line): bool => $line !== $codeLine));

    $logo = $message->embed(public_path('brand/courtflex-logo-email.png'));
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark light">
    <meta name="supported-color-schemes" content="dark light">
    <title>{{ $subjectLine }}</title>
    <style>
        @media only screen and (max-width: 600px) {
            .cf-shell { padding: 24px 12px 20px !important; }
            .cf-card { padding: 24px !important; border-radius: 14px !important; }
            .cf-title { font-size: 24px !important; line-height: 1.22 !important; }
            .cf-code { font-size: 30px !important; letter-spacing: 7px !important; }
            .cf-button { display: block !important; width: 100% !important; box-sizing: border-box !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background:#0f172a;color:#f8fafc;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;">
    <div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">
        {{ $subjectLine }} — CourtFlex
    </div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0f172a" style="width:100%;background:#0f172a;">
        <tr>
            <td align="center" class="cf-shell" style="padding:40px 16px 32px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:580px;">
                    <tr>
                        <td style="padding:0 8px 22px;">
                            <img src="{{ $logo }}" width="200" height="35" alt="CourtFlex" style="display:block;width:200px;height:35px;max-width:100%;border:0;outline:none;text-decoration:none;">
                        </td>
                    </tr>
                    <tr>
                        <td class="cf-card" bgcolor="#1e293b" style="background:#1e293b;border:1px solid #334155;border-radius:16px;padding:32px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td style="padding:0 0 14px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:11px;line-height:1.4;letter-spacing:0.16em;text-transform:uppercase;color:#2dd4bf;font-weight:700;">
                                        CourtFlex
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:0 0 18px;">
                                        <h1 class="cf-title" style="margin:0;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:28px;line-height:1.2;font-weight:800;letter-spacing:-0.025em;color:#f8fafc;">
                                            {{ $subjectLine }}
                                        </h1>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:0 0 22px;">
                                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                            <tr>
                                                <td width="42" style="height:2px;line-height:2px;font-size:0;background:#34d399;">&nbsp;</td>
                                                <td style="height:2px;line-height:2px;font-size:0;background:#334155;">&nbsp;</td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                                @if ($code)
                                    <tr>
                                        <td style="padding:0 0 12px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:16px;line-height:1.65;color:#94a3b8;">
                                            Enter this code to continue:
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="padding:0 0 22px;">
                                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#0f172a" style="width:100%;background:#0f172a;border:1px solid #334155;border-radius:12px;">
                                                <tr>
                                                    <td align="center" class="cf-code" style="padding:18px 12px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:34px;line-height:1;letter-spacing:9px;font-weight:800;color:#34d399;font-variant-numeric:tabular-nums;">
                                                        {{ $code }}
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                @endif
                                @foreach ($bodyLines as $line)
                                    <tr>
                                        <td style="padding:0 0 12px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:16px;line-height:1.65;color:#e2e8f0;">
                                            {{ $line }}
                                        </td>
                                    </tr>
                                @endforeach
                                @if ($actionUrl)
                                    <tr>
                                        <td style="padding:12px 0 0;">
                                            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                                <tr>
                                                    <td bgcolor="#059669" style="background:#059669;border-radius:999px;">
                                                        <a href="{{ $actionUrl }}" class="cf-button" style="display:inline-block;padding:14px 24px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:15px;line-height:1.2;font-weight:700;color:#ffffff;text-decoration:none;border-radius:999px;">
                                                            {{ $actionLabel ?: 'Open CourtFlex' }}
                                                        </a>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="padding:16px 0 0;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:13px;line-height:1.6;color:#94a3b8;">
                                            If the button doesn't work, copy this link into your browser:<br>
                                            <a href="{{ $actionUrl }}" style="color:#6ee7b7;text-decoration:underline;word-break:break-all;">{{ $actionUrl }}</a>
                                        </td>
                                    </tr>
                                @endif
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:22px 8px 0;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td style="border-top:1px solid #1d4466;padding:18px 0 0;">
                                        <p style="margin:0 0 6px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.5;font-weight:700;color:#e9eef4;">
                                            CourtFlex · Book, play, score, compete
                                        </p>
                                        <p style="margin:0 0 8px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#b4c2d4;">
                                            Questions? Write to <a href="mailto:{{ $supportEmail }}" style="color:#6ee7b7;text-decoration:underline;">{{ $supportEmail }}</a>.
                                        </p>
                                        <p style="margin:0 0 8px;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#b4c2d4;">
                                            <a href="{{ $websiteUrl }}" style="color:#6ee7b7;text-decoration:underline;">courtflex.online</a>
                                            &nbsp;·&nbsp;
                                            <a href="{{ $privacyUrl }}" style="color:#6ee7b7;text-decoration:underline;">Privacy policy</a>
                                            &nbsp;·&nbsp;
                                            <a href="{{ $termsUrl }}" style="color:#6ee7b7;text-decoration:underline;">Terms and conditions</a>
                                        </p>
                                        <p style="margin:0;font-family:'Inter','Segoe UI',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.6;color:#b4c2d4;">
                                            @if ($unsubscribeUrl)
                                                You get these emails because of your notification settings. <a href="{{ $unsubscribeUrl }}" style="color:#6ee7b7;text-decoration:underline;">Stop emails like this</a>.
                                            @else
                                                This is a message about your CourtFlex account. If you didn't expect it, you can ignore it.
                                            @endif
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
