@extends('platform.layout', ['loginPage' => true])
@section('title', 'تسجيل الدخول')
@section('content')
<div class="login-brand">retail-platform</div>
<div class="eyebrow">إدارة المنصة</div><h1>أهلًا بعودتك</h1>
<p class="muted">سجّل الدخول لمتابعة المؤسسات والمحلات والاشتراكات.</p>
@if($errors->any())<div class="notice errors" role="alert">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('platform.login.submit') }}">
    @csrf
    <div class="field"><label for="email">البريد الإلكتروني</label><input type="email" name="email" id="email" dir="ltr" value="{{ old('email') }}" autocomplete="username" maxlength="255" required autofocus></div>
    <div class="field"><label for="password">كلمة المرور</label><input type="password" name="password" id="password" dir="ltr" autocomplete="current-password" required></div>
    <button type="submit">تسجيل الدخول</button>
</form>
<p class="footer">الدخول مخصص لمديري المنصة المصرّح لهم.</p>
@endsection
