<!doctype html>
<html lang="ar" dir="rtl">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>دعوة محل | DR Bike Platform</title>
<main style="max-width:28rem;margin:12vh auto;padding:24px;font-family:Tahoma,Arial,sans-serif">
    <h1>دعوة محل</h1>
    <p id="invalid">افتح الرابط الكامل الذي وصلك في رسالة الدعوة.</p>
    <a id="open-app" hidden style="background:#755417;color:white;padding:12px 18px;border-radius:6px;text-decoration:none">فتح الدعوة في تطبيق الإدارة</a>
</main>
<script>
    const code = location.hash.slice(1);
    if (/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\.[0-9a-f]{64}$/.test(code)) {
        const link = document.getElementById('open-app');
        link.href = 'drbikeplatform://store-invitation/' + code;
        link.hidden = false;
        document.getElementById('invalid').hidden = true;
    }
</script>
</html>
