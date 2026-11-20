@extends('platform.layout')
@section('title', $title)
@section('content')
<div class="heading"><div><div class="eyebrow">إدارة المنصة</div><h1>{{ $title }}</h1><p class="muted">{{ $records->total() }} سجل</p></div><a class="button" href="{{ route('platform.resources.create', $resource) }}">إضافة {{ \App\Services\Platform\PlatformResources::RESOURCES[$resource][2] }}</a></div>
@if($resource === 'stores')<div class="notice">تُحفظ المحلات الجديدة كمسودات. تجهيز المحل وتشغيله سيُتاحان في خطوة لاحقة.</div>@endif
<section class="card">
<form class="search" method="get"><input name="q" value="{{ $search }}" aria-label="البحث بالاسم" placeholder="البحث بالاسم" maxlength="200"><button class="secondary">بحث</button></form>
@if($records->isEmpty())<div class="empty"><strong>{{ $search ? 'لا نتائج مطابقة' : 'لا سجلات بعد' }}</strong><p class="muted">{{ $search ? 'جرّب اسمًا آخر.' : 'ابدأ بإضافة أول سجل.' }}</p></div>
@else<div class="table-wrap"><table><thead><tr><th>الاسم</th>
@if($resource === 'stores')<th>المؤسسة</th><th>رابط المحل</th>@elseif($resource === 'subscriptions')<th>الخطة</th><th>الفترة</th>@elseif($resource === 'plans')<th>السعر</th>@endif
<th>الحالة</th><th>الإجراءات</th></tr></thead><tbody>
@foreach($records as $record)<tr>
<td>{{ $resource === 'subscriptions' ? $record->store->name : $record->name }}</td>
@if($resource === 'stores')<td>{{ $record->organization->name }}</td><td dir="ltr">{{ $record->slug }}</td>
@elseif($resource === 'subscriptions')<td>{{ $record->plan->name }}</td><td dir="ltr">{{ $record->starts_at->format('Y-m-d') }} → {{ $record->ends_at?->format('Y-m-d') ?: '—' }}</td>
@elseif($resource === 'plans')<td dir="ltr">{{ number_format($record->price_minor / ($record->currency === 'JOD' ? 1000 : 100), $record->currency === 'JOD' ? 3 : 2) }} {{ $record->currency }} / {{ $record->billing_interval === 'month' ? 'شهر' : 'سنة' }}</td>@endif
<td><span class="tag">{{ $resource === 'plans' ? ($record->is_active ? 'متاحة' : 'غير متاحة') : (['draft'=>'مسودة','active'=>'نشط','inactive'=>'غير نشط','trial'=>'تجريبي','suspended'=>'موقوف','expired'=>'منتهي','cancelled'=>'ملغى'][$record->status] ?? $record->status) }}</span></td>
<td><div class="actions"><a class="button secondary small" href="{{ route('platform.resources.edit', [$resource, $record->id]) }}">تعديل</a>
<form method="post" action="{{ route('platform.resources.destroy', [$resource, $record->id]) }}" onsubmit="return confirm('هل تريد حذف هذا السجل؟')">@csrf @method('DELETE')<button class="danger small">حذف</button></form></div></td>
</tr>@endforeach</tbody></table></div>
@include('platform.pagination', ['page' => $records])@endif
</section>
@endsection
