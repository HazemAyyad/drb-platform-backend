<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $item['nameAr'] ?: $item['nameEng'] }} — {{ $storeBrand['display_name'] }}</title>
    <style>
        body{margin:0;background:#f7f7fa;color:#17172c;font-family:system-ui,sans-serif}
        main{max-width:620px;margin:40px auto;padding:24px;background:white;border:1px solid #e4e4eb;border-radius:16px;overflow-wrap:anywhere}
        header{color:{{ $storeBrand['primary_color'] }};font-weight:700}h1{font-size:24px}p{line-height:1.8;white-space:pre-wrap}.price{font-size:22px;font-weight:700}small{color:#555}
        @media(max-width:660px){main{margin:12px;padding:20px}}
    </style>
</head>
<body><main>
    <header>{{ $storeBrand['display_name'] }}</header>
    <h1>{{ $item['nameAr'] ?: $item['nameEng'] }}</h1>
    <p>{{ $item['descriptionAr'] ?: $item['descriptionEng'] }}</p>
    <p class="price">{{ !empty($item['itemSizes']) ? 'ابتداءً من ' : '' }}{{ number_format($displayPrice, 2) }} {{ $currency === 'ILS' ? '₪' : $currency }}</p>
    <p>{{ $item['purchasable'] ? 'متاح للطلب' : 'غير متاح للطلب حاليًا' }}</p>
    <small>تابع تفاصيل المنتج والشراء من تطبيق هذا المتجر. هذه صفحة معلومات المنتج فقط.</small>
</main></body>
</html>
