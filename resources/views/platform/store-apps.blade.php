@extends('platform.layout')
@section('title', 'طلبات تطبيقات المتجر')
@section('content')
<h1>طلبات تطبيقات المتجر</h1><p class="muted">مراجعة تطبيق مستقل لكل محل. تجهيز التطبيق منفصل عن تشغيل المحل.</p>
<div class="card table-wrap"><table><thead><tr><th>المحل</th><th>التطبيق</th><th>الحالة</th><th>النسخة</th><th>المراجعة</th></tr></thead><tbody>
@forelse($rows as $row)<tr><td>{{ $row->store?->name }}</td><td>{{ $row->details['name'] }}</td><td>{{ \App\Services\Platform\StoreAppRequests::LABELS[$row->status] ?? $row->status }}</td><td>{{ $row->version }}</td><td><a href="{{ route('platform.store-apps.edit', $row->id) }}">فتح الطلب</a></td></tr>
@empty<tr><td colspan="5">لا توجد طلبات حاليًا.</td></tr>@endforelse
</tbody></table></div>@include('platform.pagination', ['page' => $rows])
@endsection
