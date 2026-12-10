<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $mailSubject }}</title>
</head>
<body dir="rtl" style="margin:0;padding:0;background:#f5f3ef;color:#28241d;font-family:Tahoma,Arial,sans-serif">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f3ef">
        <tr>
            <td align="center" style="padding:28px 12px">
                <table role="presentation" dir="rtl" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border:1px solid #e7decc;border-top:4px solid #9a721e;border-radius:12px">
                    <tr>
                        <td align="center" style="padding:8px 24px 0">
                            <img src="{{ $message->embed(resource_path('views/emails/drb-logo.png')) }}" alt="Doctor Bike" width="264" style="display:block;width:264px;max-width:100%;height:auto;border:0">
                        </td>
                    </tr>
                    <tr>
                        <td align="right" style="padding:8px 28px 28px">
                            <h1 dir="auto" style="margin:0 0 16px;color:#28241d;font-size:23px;line-height:1.6">{{ $mailSubject }}</h1>
                            @foreach (preg_split('/\R/u', $mailBody) as $line)
                                @if (str_starts_with($line, rtrim(config('app.url'), '/').'/platform/store-invitation#'))
                                    <p style="margin:16px 0"><a href="{{ $line }}" style="display:inline-block;background:#755417;color:#fff;padding:9px 18px;border-radius:6px;text-decoration:none">فتح دعوة المحل</a></p>
                                @else
                                    <div dir="auto" style="min-height:12px;font-size:16px;line-height:1.9;overflow-wrap:anywhere">{{ $line }}</div>
                                @endif
                            @endforeach
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
