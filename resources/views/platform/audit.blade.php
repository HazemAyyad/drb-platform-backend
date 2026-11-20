@extends('platform.layout')
@section('title', 'سجل التدقيق')
@section('content')
<div class="heading"><div><div class="eyebrow">الرقابة والمتابعة</div><h1>سجل التدقيق</h1><p class="muted">عمليات الدخول والتغييرات على بيانات المنصة.</p></div></div>
<section class="card"><div class="table-wrap"><table><thead><tr><th>الوقت</th><th>العملية</th><th>المدير</th><th>التفاصيل</th></tr></thead><tbody>
@forelse($logs as $log)<tr><td dir="ltr">{{ $log->created_at->format('Y-m-d H:i:s') }}</td><td>{{ $log->action_label }}</td><td>{{ $log->actor?->name ?: 'النظام' }}</td><td class="audit-details"><details><summary>{{ $log->subject_label }}</summary><pre>{{ json_encode(['id'=>$log->subject_id,'before'=>$log->before,'after'=>$log->after], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details></td></tr>
@empty<tr><td colspan="4">لا نشاطات مسجلة بعد.</td></tr>@endforelse
</tbody></table></div>@include('platform.pagination', ['page'=>$logs])</section>
@endsection
