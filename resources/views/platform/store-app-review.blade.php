@extends('platform.layout')
@section('title', 'مراجعة تطبيق المتجر')
@section('content')
<h1>{{ $row->details['name'] }}</h1><p>الحالة: {{ \App\Services\Platform\StoreAppRequests::LABELS[$row->status] ?? $row->status }} · الإصدار {{ $row->version }}</p>
<div class="card"><h2>بيانات الطلب</h2><dl>@foreach($row->details as $key => $value)<dt>{{ $key }}</dt><dd>{{ is_array($value) ? implode('، ', $value) : $value }}</dd>@endforeach</dl>
<p>هوية المحل محفوظة مع الطلب بإصدار {{ $row->branding_snapshot['version'] ?? '—' }}. راجع أصول الأيقونة والسبلاش وملف البناء قبل اعتماد النسخة.</p>
@if(!empty($row->branding_snapshot['logo_base64']))<img alt="شعار المحل المقدم" width="96" height="96" src="data:image/png;base64,{{ $row->branding_snapshot['logo_base64'] }}">@endif
</div>
@if(count($next))<form class="card" method="post" action="{{ route('platform.store-apps.review', $row->id) }}">@csrf
<input type="hidden" name="expected_version" value="{{ $row->version }}"><label>الحالة التالية<select name="status">@foreach($next as $state)<option value="{{ $state }}">{{ \App\Services\Platform\StoreAppRequests::LABELS[$state] ?? $state }}</option>@endforeach</select></label>
<div class="form-grid">@foreach(['android_id'=>'معرف Android','ios_id'=>'معرف iOS','artifact_sha256'=>'SHA256 للملف','source_commit'=>'Commit المصدر','app_version'=>'إصدار التطبيق','build_number'=>'رقم البناء','store_url'=>'رابط صفحة النشر','note'=>'ملاحظة المراجعة أو سبب الفشل'] as $key=>$label)
<label>{{ $label }}<input name="{{ $key }}" value="{{ old($key, $row->{$key} ?? '') }}" maxlength="{{ $key === 'note' ? 1000 : 500 }}"></label>@endforeach</div>
<p class="muted">هذه الصفحة تسجل المراجعة والأدلة فقط؛ لا تبني أو ترفع أو تنشر تلقائيًا.</p><button>حفظ الحالة</button></form>@endif
<div class="card"><h2>سجل المحاولات والمراجعة</h2>@foreach($events as $event)<p>{{ $event->version }} · {{ $event->status }} · {{ $event->created_at }}</p><pre>{{ json_encode($event->metadata, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) }}</pre>@endforeach</div>
@endsection
