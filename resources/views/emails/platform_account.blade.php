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
                        <td align="center" style="padding:28px 24px 20px">
                            <img src="{{ $message->embed(resource_path('views/emails/drb-logo.png')) }}" alt="{{ $brandName }}" width="108" style="display:block;width:108px;max-width:100%;height:auto;border:0">
                            <div dir="ltr" style="padding-top:12px;color:#5c4819;font-size:15px;font-weight:bold">{{ $brandName }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td align="right" style="padding:8px 28px 28px">
                            <h1 dir="auto" style="margin:0 0 16px;color:#28241d;font-size:23px;line-height:1.6">{{ $mailSubject }}</h1>
                            @foreach (preg_split('/\R/u', $mailBody) as $line)
                                <div dir="auto" style="min-height:12px;font-size:16px;line-height:1.9;overflow-wrap:anywhere">{{ $line }}</div>
                            @endforeach
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
