@extends('platform.layout')
@section('title', 'تحديثات DRB')
@section('content')
<style>
.release{margin-bottom:16px}.release summary{display:flex;align-items:center;gap:12px;cursor:pointer;flex-wrap:wrap}
.release summary strong{font-size:19px;flex:1}.release summary::after{content:'تعديل ↓';color:var(--brand)}
.release[open] summary::after{content:'طي ↑'}.release form{border-top:1px solid var(--line);margin-top:18px;padding-top:16px}
.release .state{background:var(--pale);color:var(--brand);padding:3px 12px;border-radius:16px}
.release .required{background:#fff1dd;color:#914300}.release .off{background:#eef1f2;color:#52656c}
.release textarea{font:inherit;border:1px solid var(--line);border-radius:8px;padding:10px;width:100%;resize:vertical}
.release small{color:var(--muted)}.release .confirm{display:block;margin:16px 0;color:#884203}
</style>
<div class="eyebrow">تطبيق الإدارة · جميع المحلات</div>
<h1>تحديثات DRB</h1>
<p class="muted">انشر النسخة أولًا ثم فعّل التنبيه للنظام المطلوب. يقارن التطبيق رقم الإصدار أولًا ثم رقم البناء عند تساوي الإصدارين.</p>
@php $modes = ['off'=>'متوقف', 'optional'=>'اختياري', 'required'=>'إجباري للجميع']; @endphp
@foreach($systems as $key => $name)
@php
    $row = $updates->get($key);
    $editing = old('system') === $key;
    $value = fn($field, $default = '') => $editing ? old($field) : ($row->$field ?? $default);
    $mode = $row->mode ?? 'off';
@endphp
<details class="card release" @if($editing || (!old('system') && $loop->first)) open @endif>
<summary>
    <strong dir="ltr">{{ $name }}</strong>
    <span dir="ltr">{{ $row ? $row->latest_version.' ('.$row->latest_build.')' : '—' }}</span>
    <span class="state {{ $mode }}">{{ $mode === 'optional' && $row->minimum_build ? 'إجباري تحت الحد الأدنى' : $modes[$mode] }}</span>
</summary>
<form method="post" action="{{ route('platform.app-updates.save', $key) }}">
    @csrf
    <input type="hidden" name="system" value="{{ $key }}">
    <div class="form-grid">
        <label class="field full">حالة التنبيه
            <select name="mode">@foreach($modes as $id => $label)<option value="{{ $id }}" @selected($value('mode','off') === $id)>{{ $label }}</option>@endforeach</select>
        </label>
        <label class="field">آخر إصدار<input dir="ltr" name="latest_version" required placeholder="1.0.2" value="{{ $value('latest_version') }}"></label>
        <label class="field">رقم البناء المنشور<input dir="ltr" name="latest_build" type="number" min="1" required value="{{ $value('latest_build') }}"></label>
        <label class="field">أقل إصدار مدعوم<input dir="ltr" name="minimum_version" placeholder="1.0.1" value="{{ $value('minimum_version') }}"></label>
        <label class="field">أقل رقم بناء مدعوم<input dir="ltr" name="minimum_build" type="number" min="0" required value="{{ $value('minimum_build',0) }}"></label>
        <small class="field full">للتحديث الاختياري بالكامل اترك أقل إصدار فارغًا ورقم بنائه صفرًا. إدخال رقم بناء وحده يطبّقه على آخر إصدار ويفرض التحديث على كل الإصدارات الأقدم.</small>
        <label class="field full">رابط المتجر أو التحميل<input dir="ltr" type="url" required name="url" placeholder="https://" value="{{ $value('url') }}"></label>
        <label class="field full">عنوان التنبيه<input name="title" required maxlength="100" value="{{ $value('title','تحديث جديد متاح') }}"></label>
        <label class="field full">رسالة التحديث<textarea required rows="3" maxlength="1000" name="message">{{ $value('message','حدّث تطبيق DRB للحصول على آخر التحسينات.') }}</textarea></label>
    </div>
    <label class="confirm"><input type="checkbox" name="confirmed" value="1"> تأكدت من توفر النسخة لجميع المستخدمين المعنيين. مطلوب فقط عند فرض التحديث على أي مستخدم.</label>
    <button>حفظ إعدادات {{ $name }}</button>
</form>
</details>
@endforeach
@endsection
