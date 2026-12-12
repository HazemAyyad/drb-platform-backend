@extends('platform.layout')
@section('title', 'تقرير نسخ DRB')
@section('content')
<div class="heading"><div><div class="eyebrow">تطبيق الإدارة</div><h1>تقرير نسخ DRB</h1>
<p class="muted">آخر نسخة سجّلها كل جهاز عند فتح المحل. يشمل التقرير النسخ الداعمة للتسجيل المركزي فقط.</p></div>
<a class="button" href="{{ route('platform.app-updates') }}">إدارة التحديثات</a></div>
<form class="card" style="display:flex;gap:16px;align-items:end;flex-wrap:wrap;margin-bottom:20px">
<label class="field">المحل<select name="store"><option value="">كل المحلات</option>
@foreach($stores as $store)<option value="{{ $store->id }}" @selected(request('store') === $store->id)>{{ $store->name }}</option>@endforeach
</select></label>
<label class="field">النظام<select name="platform"><option value="">كل الأنظمة</option>
@foreach($systems as $key => $name)<option value="{{ $key }}" @selected(request('platform') === $key)>{{ $name }}</option>@endforeach
</select></label>
<button>عرض التقرير</button><a href="{{ route('platform.app-versions') }}">إلغاء التصفية</a>
</form>
<section class="card" style="margin-bottom:20px"><h2>توزيع الإصـدارات</h2>
<div class="table-wrap"><table><thead><tr><th>النظام</th><th>الإصدار</th><th>رقم البناء</th><th>الأجهزة</th><th>الحسابات</th></tr></thead><tbody>
@forelse($summary as $item)
<tr><td>{{ $systems[$item->platform] }}</td><td dir="ltr">{{ $item->version }}</td><td>{{ $item->build }}</td><td>{{ $item->devices }}</td><td>{{ $item->accounts }}</td></tr>
@empty<tr><td colspan="5">لم تُسجّل أجهزة بعد ضمن هذا النطاق.</td></tr>@endforelse
</tbody></table></div></section>
<section class="card"><h2>آخر استخدام لكل حساب وجهاز داخل المحل</h2>
<div class="table-wrap"><table><thead><tr><th>المحل</th><th>الحساب</th><th>النظام</th><th>الإصدار والبناء</th><th>آخر تسجيل</th></tr></thead><tbody>
@forelse($rows as $row)
<tr><td>{{ $row->shop }}</td><td>{{ $row->account }}</td><td>{{ $systems[$row->platform] }}</td><td dir="ltr">{{ $row->version }} ({{ $row->build }})</td><td dir="ltr">{{ $row->last_seen_at }}</td></tr>
@empty<tr><td colspan="5">لا توجد سجلات.</td></tr>@endforelse
</tbody></table></div>@include('platform.pagination', ['page'=>$rows])</section>
@endsection
