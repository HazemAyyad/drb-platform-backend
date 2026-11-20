@extends('platform.layout')
@section('title', 'نظرة عامة')
@section('content')
<div class="heading"><div><div class="eyebrow">لوحة التحكم</div><h1>نظرة عامة على المنصة</h1><p class="muted">كل المؤسسات والمحلات والاشتراكات في مكان واحد.</p></div>
<a class="button" href="{{ route('platform.resources.create', 'organizations') }}">إضافة مؤسسة</a></div>
<div class="cards">
@foreach(\App\Services\Platform\PlatformResources::RESOURCES as $key => $definition)
<section class="card stat"><span>{{ $definition[1] }}</span><strong>{{ number_format($counts[$key]) }}</strong><a href="{{ route('platform.resources.index', $key) }}">إدارة {{ $definition[1] }} ←</a></section>
@endforeach
</div>
<section class="card"><div class="heading"><h2>آخر النشاطات</h2><a href="{{ route('platform.audit') }}">عرض السجل</a></div>
@if($recent->isEmpty())<div class="empty"><strong>لا نشاطات بعد</strong><p class="muted">ستظهر عمليات الإدارة المسجلة هنا.</p></div>
@else<div class="table-wrap"><table><thead><tr><th>العملية</th><th>السجل</th><th>الوقت</th></tr></thead><tbody>
@foreach($recent as $log)<tr><td>{{ $log->action_label }}</td><td>{{ $log->subject_label }}</td><td dir="ltr">{{ $log->created_at->format('Y-m-d H:i') }}</td></tr>@endforeach
</tbody></table></div>@endif</section>
@endsection
