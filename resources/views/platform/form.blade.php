@extends('platform.layout')
@section('title', ($record ? 'تعديل ' : 'إضافة ').$singular)
@section('content')
@php($value = fn($key, $default = '') => old($key, $record?->getAttribute($key) ?? $default))
<div class="heading"><div><a href="{{ route('platform.resources.index', $resource) }}">{{ $title }} ←</a><h1>{{ $record ? 'تعديل ' : 'إضافة ' }}{{ $singular }}</h1></div></div>
<form class="card form-card" method="post" action="{{ $record ? route('platform.resources.update', [$resource, $record->id]) : route('platform.resources.store', $resource) }}">
@csrf @if($record) @method('PUT') @endif
<div class="form-grid">
@if($resource !== 'subscriptions')
<div class="field full"><label for="name">الاسم</label><input id="name" name="name" value="{{ $value('name') }}" maxlength="255" required></div>
@endif
@if($resource === 'organizations')
<div class="field"><label for="billing_email">بريد الفوترة</label><input id="billing_email" type="email" dir="ltr" name="billing_email" value="{{ $value('billing_email') }}" maxlength="255"></div>
<div class="field"><label for="owner_email">ربط مالك للمؤسسة</label><input id="owner_email" type="email" dir="ltr" name="owner_email" value="{{ old('owner_email') }}" maxlength="255"><small>بريد حساب موجود في تطبيق الإدارة.</small></div>
<div class="field"><label for="new_store_plan_id">خطة المحلات الجديدة من التطبيق</label><select id="new_store_plan_id" name="new_store_plan_id"><option value="">الإضافة الذاتية غير مفعّلة</option>@foreach($plans as $plan)<option value="{{ $plan->id }}" @selected($value('new_store_plan_id') === $plan->id)>{{ $plan->name }}{{ $plan->is_active ? '' : ' (غير متاحة)' }}</option>@endforeach</select></div>
<div class="field"><label for="status">الحالة</label><select id="status" name="status"><option value="active" @selected($value('status','active') === 'active')>نشطة</option><option value="inactive" @selected($value('status') === 'inactive')>غير نشطة</option></select></div>
@elseif($resource === 'stores')
<div class="field"><label for="organization_id">المؤسسة</label><select id="organization_id" name="organization_id" required><option value="">اختر المؤسسة</option>@foreach($organizations as $organization)<option value="{{ $organization->id }}" @selected($value('organization_id') === $organization->id)>{{ $organization->name }}</option>@endforeach</select></div>
<div class="field"><label for="slug">اسم المحل في الرابط</label><input id="slug" name="slug" dir="ltr" value="{{ $value('slug') }}" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="100" required><small>حروف إنجليزية صغيرة وأرقام وشرطات، مثل my-store.</small></div>
<div class="field"><label for="timezone">المنطقة الزمنية</label><input id="timezone" name="timezone" dir="ltr" value="{{ $value('timezone','Asia/Hebron') }}" list="timezones" required><datalist id="timezones"><option value="Asia/Hebron"><option value="Asia/Amman"><option value="Asia/Riyadh"><option value="UTC"></datalist></div>
<div class="field"><label for="currency">عملة المحل</label><select id="currency" name="currency">@foreach(['ILS'=>'شيكل','USD'=>'دولار أمريكي','JOD'=>'دينار أردني'] as $code=>$label)<option value="{{ $code }}" @selected($value('currency','ILS') === $code)>{{ $label }} ({{ $code }})</option>@endforeach</select></div>
<input type="hidden" name="business_type" value="retail"><div class="full notice">النشاط: تجزئة · الحالة: مسودة. حفظ البيانات لا يُنشئ قاعدة تشغيل للمحل.</div>
@elseif($resource === 'plans')
<div class="field"><label for="code">رمز الخطة</label><input id="code" name="code" dir="ltr" value="{{ $value('code') }}" pattern="[a-z0-9_-]+" maxlength="80" required></div>
<div class="field"><label for="price">السعر</label><input id="price" name="price" inputmode="decimal" dir="ltr" value="{{ old('price', $record ? number_format($record->price_minor / ($record->currency === 'JOD' ? 1000 : 100), $record->currency === 'JOD' ? 3 : 2, '.', '') : '0.00') }}" required></div>
<div class="field"><label for="currency">العملة</label><select id="currency" name="currency">@foreach(['ILS','USD','JOD'] as $code)<option @selected($value('currency','ILS') === $code)>{{ $code }}</option>@endforeach</select></div>
<div class="field"><label for="billing_interval">دورة الاشتراك</label><select id="billing_interval" name="billing_interval"><option value="month" @selected($value('billing_interval','month') === 'month')>شهري</option><option value="year" @selected($value('billing_interval') === 'year')>سنوي</option></select></div>
<div class="field"><label for="is_active">الإتاحة</label><select id="is_active" name="is_active"><option value="1" @selected((string)$value('is_active',1) === '1')>متاحة</option><option value="0" @selected(!(bool)$value('is_active',1))>غير متاحة</option></select></div>
<div class="full"><h2>مزايا الخطة</h2><p class="muted">أضف المزايا وقيمها عند الحاجة. تغيير السعر لا ينفذ تحصيلًا ماليًا.</p>
<div id="features">@foreach(old('features', $record?->features?->map(fn($feature)=>['key'=>$feature->key,'value'=>$feature->value])->all() ?? []) as $i=>$feature)<div class="feature"><input name="features[{{ $i }}][key]" value="{{ $feature['key'] ?? '' }}" aria-label="رمز الميزة" placeholder="رمز الميزة" dir="ltr" required><input name="features[{{ $i }}][value]" value="{{ $feature['value'] ?? '' }}" aria-label="قيمة الميزة" placeholder="القيمة" required><button type="button" class="danger small" onclick="this.parentElement.remove()">إزالة</button></div>@endforeach</div>
<button type="button" class="secondary small" id="add-feature">إضافة ميزة</button></div>
@elseif($resource === 'subscriptions')
<div class="field"><label for="store_id">المحل</label><select id="store_id" name="store_id" required><option value="">اختر المحل</option>@foreach($stores as $store)<option value="{{ $store->id }}" @selected($value('store_id') === $store->id)>{{ $store->name }}</option>@endforeach</select></div>
<div class="field"><label for="plan_id">الخطة</label><select id="plan_id" name="plan_id" required><option value="">اختر الخطة</option>@foreach($plans as $plan)<option value="{{ $plan->id }}" @selected($value('plan_id') === $plan->id)>{{ $plan->name }}{{ $plan->is_active ? '' : ' (غير متاحة)' }}</option>@endforeach</select></div>
<div class="field"><label for="status">حالة الاشتراك</label><select id="status" name="status">@foreach(['trial'=>'تجريبي','active'=>'نشط','suspended'=>'موقوف','expired'=>'منتهي','cancelled'=>'ملغى'] as $code=>$label)<option value="{{ $code }}" @selected($value('status','trial') === $code)>{{ $label }}</option>@endforeach</select></div>
<div class="field"><label for="starts_at">بداية الاشتراك</label><input type="date" id="starts_at" name="starts_at" value="{{ old('starts_at', $record?->starts_at?->format('Y-m-d') ?? now()->format('Y-m-d')) }}" required></div>
<div class="field"><label for="ends_at">نهاية الاشتراك</label><input type="date" id="ends_at" name="ends_at" value="{{ old('ends_at', $record?->ends_at?->format('Y-m-d')) }}"></div>
<div class="full notice">حفظ الاشتراك لا يُفعّل مسودة المحل تلقائيًا. لا تحصيل مالي آلي في هذه المرحلة.</div>
@endif
</div><div class="form-actions"><button type="submit">حفظ {{ $singular }}</button><a class="button secondary" href="{{ route('platform.resources.index', $resource) }}">إلغاء</a></div>
</form>
@if($resource === 'plans')
<script>
document.getElementById('add-feature').addEventListener('click',()=>{
const container=document.getElementById('features');
const index=Math.max(-1,...Array.from(container.querySelectorAll('input[name$="[key]"]')).map(input=>Number(input.name.match(/\[(\d+)\]/)[1])))+1;
const row=document.createElement('div');row.className='feature';
row.innerHTML=`<input name="features[${index}][key]" aria-label="رمز الميزة" placeholder="رمز الميزة" dir="ltr" required><input name="features[${index}][value]" aria-label="قيمة الميزة" placeholder="القيمة" required><button type="button" class="danger small">إزالة</button>`;
row.querySelector('button').addEventListener('click',()=>row.remove());container.appendChild(row);row.querySelector('input').focus();
});
</script>
@endif
@endsection
