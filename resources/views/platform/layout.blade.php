<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'إدارة المنصة') · retail-platform</title>
    <style>
        :root{color-scheme:light;--ink:#142c35;--muted:#61737b;--line:#dce6e7;--brand:#136b63;--pale:#e8f4ef}
        *{box-sizing:border-box}body{margin:0;background:#f4f7f6;color:var(--ink);font:15px/1.7 Tahoma,Arial,sans-serif}a{color:var(--brand);text-decoration:none}a:hover{text-decoration:underline}
        button,input,select{font:inherit}button,a,input,select{outline-offset:4px}button,.button{border:0;border-radius:8px;padding:10px 18px;background:var(--brand);color:white;cursor:pointer;font-weight:600;display:inline-block;text-align:center}.button:hover{text-decoration:none;background:#10564f}.secondary{background:#edf2f3;color:var(--ink)}.danger{background:#fcefee;color:#a32a2a}.small{padding:5px 12px;font-size:13px}
        .shell{display:grid;grid-template-columns:230px minmax(0,1fr);min-height:100vh}.sidebar{background:#142f35;color:#e5efef;padding:30px 22px;display:flex;flex-direction:column;gap:28px}.brand{font-size:19px;font-weight:bold;direction:ltr;text-align:right;color:#fff;letter-spacing:-.5px}.brand small{display:block;font-size:12px;color:#a8c3c4;direction:rtl;font-weight:normal;letter-spacing:0}
        nav{display:grid;gap:7px}nav a{color:#dce8e8;padding:11px 14px;border-radius:8px}nav a[aria-current=page]{background:#285155;color:white}nav a:hover{background:#23474c;text-decoration:none}.sidebar-note{margin-top:auto;font-size:12px;color:#a8c3c4}.main{min-width:0}.topbar{background:white;border-bottom:1px solid var(--line);padding:16px 36px;display:flex;align-items:center;justify-content:space-between;gap:16px}.identity{font-size:13px}.identity small{color:var(--muted);display:block}.content{padding:32px 36px 48px;max-width:1500px;margin:auto}
        h1{font-size:28px;line-height:1.4;margin:5px 0 8px;letter-spacing:-.5px}h2{font-size:18px;margin:0 0 20px}p{margin:0 0 16px}.muted{color:var(--muted)}.eyebrow{font-size:12px;color:var(--brand);font-weight:bold;letter-spacing:.4px}.heading{display:flex;justify-content:space-between;align-items:center;gap:18px;margin-bottom:25px}.card{background:white;border:1px solid var(--line);border-radius:12px;padding:24px;box-shadow:0 2px 6px #102a3203}.cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin:24px 0}.stat strong{display:block;font:600 36px/1.5 Arial;margin-top:8px}.stat span{font-size:13px;color:var(--muted)}.stat a{font-size:12px}.notice{padding:14px 18px;border-radius:8px;background:var(--pale);border:1px solid #c8e5da;margin:16px 0}.errors{background:#fff2ef;border-color:#f2d4cb;color:#973c2b}.errors ul{margin:0;padding-right:20px}.tag{font-size:12px;padding:4px 10px;border-radius:16px;background:#edf3f4;display:inline-block;white-space:nowrap}.empty{text-align:center;padding:55px 20px}.empty strong{display:block;font-size:18px;margin-bottom:8px}.table-wrap{overflow-x:auto}table{border-collapse:collapse;width:100%;text-align:right;white-space:nowrap}th{font-size:12px;color:var(--muted);font-weight:normal;padding:10px 14px;border-bottom:1px solid var(--line)}td{padding:16px 14px;border-bottom:1px solid #edf1f1;font-size:14px}tr:last-child td{border-bottom:0}.actions{display:flex;align-items:center;gap:8px}.search{display:flex;gap:8px;max-width:480px;margin-bottom:20px}.search input{flex:1;min-width:0}input,select{background:white;border:1px solid #cbd9db;border-radius:7px;padding:10px 12px;width:100%;color:var(--ink)}input:focus,select:focus{border-color:var(--brand)}label{display:block;font-size:13px;font-weight:bold;margin-bottom:7px}.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:22px}.field small{display:block;color:var(--muted);font-size:12px;margin-top:5px}.full{grid-column:1/-1}.form-actions{display:flex;gap:12px;margin-top:28px;padding-top:22px;border-top:1px solid var(--line)}.feature{display:grid;grid-template-columns:1fr 1fr auto;gap:10px;margin:10px 0}.form-card{max-width:900px}.pagination{margin-top:20px;display:flex;justify-content:space-between;align-items:center;font-size:13px}.audit-details{white-space:normal;min-width:200px;max-width:480px}pre{font:12px/1.6 monospace;white-space:pre-wrap;overflow-wrap:anywhere;direction:ltr;text-align:left}.login-page{min-height:100vh;display:grid;place-items:center;padding:24px;background:radial-gradient(ellipse at 15% 0%,#d7ebe3,transparent 60%),#f4f7f6}.login-card{width:100%;max-width:440px;padding:38px}.login-brand{color:var(--brand);font:bold 20px Arial;direction:ltr;text-align:right;margin-bottom:30px}.login-card .field{margin:20px 0}.login-card button{width:100%;margin-top:10px}.login-card h1{font-size:26px}.footer{font-size:12px;color:var(--muted);margin-top:28px}
        @media(max-width:1000px){.shell{grid-template-columns:190px minmax(0,1fr)}.cards{grid-template-columns:repeat(2,minmax(0,1fr))}.content{padding:24px}.topbar{padding:16px 24px}.sidebar{padding:24px 14px}}
        @media(max-width:650px){.shell{display:block}.sidebar{padding:18px;gap:14px}.brand{font-size:17px}.sidebar-note{display:none}nav{display:flex;overflow-x:auto;gap:5px}nav a{padding:7px 10px;font-size:13px;white-space:nowrap}.topbar{padding:12px 18px}.content{padding:22px 16px}.form-grid{grid-template-columns:1fr}.heading{align-items:flex-start}.heading h1{font-size:24px}.card{padding:18px}.cards{gap:12px}.stat strong{font-size:30px}.heading .button{padding:8px 12px;white-space:nowrap}.feature{grid-template-columns:1fr}.feature button{justify-self:start}.login-card{padding:26px}}
    </style>
</head>
@if(!empty($loginPage))
<body class="login-page"><main class="card login-card">@yield('content')</main></body>
@else
<body><div class="shell">
    <aside class="sidebar"><div class="brand">retail-platform<small>إدارة المنصة</small></div>
        <nav aria-label="التنقل الرئيسي">
            <a href="{{ route('platform.dashboard') }}" @if(request()->routeIs('platform.dashboard')) aria-current="page" @endif>نظرة عامة</a>
            @foreach(\App\Services\Platform\PlatformResources::RESOURCES as $key => $definition)
                <a href="{{ route('platform.resources.index', $key) }}" @if(request()->route('resource') === $key) aria-current="page" @endif>{{ $definition[1] }}</a>
            @endforeach
            <a href="{{ route('platform.app-updates') }}" @if(request()->routeIs('platform.app-updates*')) aria-current="page" @endif>تحديثات DRB</a>
            <a href="{{ route('platform.app-versions') }}" @if(request()->routeIs('platform.app-versions')) aria-current="page" @endif>تقرير نسخ DRB</a>
            <a href="{{ route('platform.audit') }}" @if(request()->routeIs('platform.audit')) aria-current="page" @endif>سجل التدقيق</a>
            @if(config('platform.store_app_requests_enabled'))<a href="{{ route('platform.store-apps') }}" @if(request()->routeIs('platform.store-apps*')) aria-current="page" @endif>طلبات تطبيقات المتجر</a>@endif
        </nav>
        <div class="sidebar-note">بيانات المنصة المركزية<br>إدارة المؤسسات والاشتراكات</div>
    </aside>
    <div class="main"><header class="topbar"><div class="identity">{{ auth('platform')->user()->name }}<small>مدير المنصة</small></div>
        <form method="post" action="{{ route('platform.logout') }}">@csrf<button class="secondary small">تسجيل الخروج</button></form>
    </header><main class="content">
        @if(session('status'))<div class="notice" role="status">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="notice errors" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @yield('content')
    </main></div>
</div></body>
@endif
</html>
