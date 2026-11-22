@extends('platform.layout', ['loginPage' => true])
@section('title', 'طلب تطبيق متجر')
@section('content')
<h1>طلب تطبيق متجر</h1><p>سجل دخولك بحساب مالك المحل لتقديم بيانات تطبيقك ومتابعة المراجعة.</p>
@if(!config('platform.store_app_requests_enabled'))
<p role="status">طلبات تطبيقات المتجر غير متاحة حاليًا.</p>
@else
<form id="login"><label>البريد الإلكتروني<input name="email" type="email" autocomplete="username" required></label><label>كلمة المرور<input name="password" type="password" autocomplete="current-password" required></label><button>دخول</button></form>
<section id="workspace" hidden><label>المحل<select id="stores"></select></label><p id="state"></p>
<form id="details"><label>اسم التطبيق<input name="name" maxlength="60" required></label><label>وصف المتجر<input name="description" maxlength="2000" required></label><label>اللغات<select name="language"><option value="ar">العربية</option><option value="en">English</option><option value="he">עברית</option></select></label>
<label>بريد الدعم<input name="support_email" type="email" required></label><label>رابط الدعم<input name="support_url" type="url" required></label><label>رابط الخصوصية<input name="privacy_url" type="url" required></label>
<p>تؤخذ نسخة من شعار وألوان هوية المحل عند تقديم الطلب. يتواصل الفريق معك لاستكمال أصول الأيقونة والسبلاش عند الحاجة.</p>
<button name="action" value="draft">حفظ مسودة</button><button name="action" value="submit">إرسال للمراجعة</button></form><button id="logout" class="secondary">خروج</button></section>
<p id="notice" role="status" aria-live="polite"></p>
<script>
(() => {
    let token = null, version = 0, busy = false;
    const labels = @json(\App\Services\Platform\StoreAppRequests::LABELS);
    const base = @json(url('/api/platform/')) + '/';
    const $ = id => document.getElementById(id);
    async function api(path, method='GET', body=null) {
        const response = await fetch(base + path, {method, credentials:'omit', redirect:'error', headers:{'Accept':'application/json', ...(body ? {'Content-Type':'application/json'} : {}), ...(token ? {'Authorization':'Bearer '+token} : {})}, body:body ? JSON.stringify(body) : null});
        const result = await response.json();
        if (!response.ok) throw new Error(response.status===409 ? 'تغير الطلب. أعد اختيار المحل لتحديثه.' : 'تعذر تنفيذ الإجراء. تحقق من البيانات والصلاحية والاتصال.');
        return result;
    }
    async function guarded(work) { if(busy) return; busy=true; $('stores').disabled=true; try { $('notice').textContent='جارٍ التنفيذ…'; await work(); $('notice').textContent='تم.'; } catch(error) { $('notice').textContent=error.message; } finally {busy=false; $('stores').disabled=false;} }
    async function load() {
        $('details').reset(); version=0; $('state').textContent='جارٍ تحميل الطلب…';
        for(const item of $('details').elements) item.disabled=true;
        const row=(await api('stores/'+$('stores').value+'/app-request')).app_request; version=row?.version ?? 0;
        $('state').textContent=row ? 'الحالة: '+(labels[row.status] ?? 'قيد المعالجة')+(row.review_note ? ' · '+row.review_note : '') : 'طلب جديد';
        for(const [key,value] of Object.entries(row?.details ?? {})) if($('details').elements[key]) $('details').elements[key].value=value;
        $('details').elements.language.value=row?.details?.languages?.[0] ?? 'ar';
        for(const item of $('details').elements) item.disabled=!!row && !['draft','needs_changes'].includes(row.status);
    }
    $('login').onsubmit=e=>{e.preventDefault(); guarded(async()=>{
        token=(await api('auth/login','POST',Object.fromEntries(new FormData(e.target)))).platform_token;
        const stores=(await api('stores')).stores.filter(s=>s.role==='owner' && s.available);
        $('stores').replaceChildren(...stores.map(s=>new Option(s.display_name ?? s.name,s.id)));
        if(!stores.length) throw new Error('لا توجد محلات متاحة بصلاحية مالك.');
        $('login').reset(); $('login').hidden=true; $('workspace').hidden=false; await load();
    });};
    $('stores').onchange=()=>guarded(load);
    $('details').onsubmit=e=>{e.preventDefault(); guarded(async()=>{
        const body=Object.fromEntries(new FormData(e.target)); body.languages=[body.language]; delete body.language;
        body.expected_version=version; body.submit=e.submitter?.value==='submit';
        await api('stores/'+$('stores').value+'/app-request','PUT',body); await load();
    });};
    $('logout').onclick=()=>guarded(async()=>{ try { await api('auth/logout','POST',{}); } finally {token=null; $('workspace').hidden=true; $('details').reset(); $('login').hidden=false;} });
})();
</script>
@endif
@endsection
