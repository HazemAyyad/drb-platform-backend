# تثبيت الإدارة الموحدة على بيئة HTTPS التجريبية

24 نوفمبر2026، بطلب المستخدم تثبيت تطبيق الإدارة أيضًا على الجوال. حدثت الحزمة الحالية `com.retailplatform.admin` باستخدام `adb install -r`، دون استبدال أو مسح أي تطبيق أصلي. الاسم المثبت `retail-platform`، Debug، الإصدار1.0.0/build68، arm64.

## المصدر والملف

- المصدر النظيف: `e51e5a7a945c9c22227f092393f760290593af5c` من `C:/flutter_projects/retail-platform-admin-app`.
- رابط البناء: `https://retail-platform.dr-bike.shop/` عبر `RETAIL_PLATFORM_URL`؛ لم يفعل `RETAIL_ALLOW_LOCAL_HTTP`.
- [APK](F:/retail-platform-build-cache/admin-preview/57febc64-08f2-4258-b25b-a1e887c6873a/admin-preview.apk)، الحجم176,596,235 بايت.
- SHA256: `650a6c58166d44e8068d593e3e3eccb7744716b31cb42b6e7998c7c090181df2`.
- شهادة Debug SHA256: `6b4e3645fc16884962bbe67b0474ea2de48e8c19f5811640d6f18ad1588cb804`.
- [manifest](F:/retail-platform-build-cache/admin-preview/57febc64-08f2-4258-b25b-a1e887c6873a/manifest.json).

المشروع وGit بقيا على C. نسخت ملفات Git إلى مسار مؤقت جديد على F دون `.git` أو إعدادات توقيع أو أسرار؛ نسخت إعدادَي SDK/Gradle المحليين فقط. نجح `pub get --offline` ثم بناء Debug هناك. لا تغيير لكود الواجهة أو السبلاش، ولا Push أو Play أو رفع ملفات خادم في هذه الدفعة.

```powershell
flutter build apk --debug --no-pub --target-platform android-arm64 --build-name=1.0.0 --build-number=68 --dart-define=RETAIL_PLATFORM_URL=https://retail-platform.dr-bike.shop/
```

## الفحص المنفذ وحدوده

الجهاز2201117SI، Android13، serial `ZD4DMV5L7TEUQ45H` ظهر بحالة `device` قبل التثبيت. نجح تحقق aapt2 ومعرّف الحزمة والإصدار والتوقيع، ثم طابق SHA256 لملف `base.apk` المثبت ملف البناء. بصمتا `com.application.doctorbike` و`com.mahm.doctor_bike` قبل التثبيت وبعده متطابقتان.

فتح التطبيق شاشة الدخول الأصلية. دخل حساب المالك المصطنع عبر UI وظهرت صفحة اختيار المحل، ببطاقتين جاهزتين لدكتور بايك التجريبي والتميّز التجريبي. بقي التطبيق على هذه الصفحة. لا حاجة لخادم الكمبيوتر أو USB reverse لهذه النسخة؛ يمكن فصل الجوال بعد التثبيت، مع توفر الإنترنت للاستخدام.

نجحت6 طلبات HTTPS مستقلة: دخول المالك، هويته، المحلان وعضوية المالك، bootstrap لكل محل، وخروج جلسة الفحص. لا كلمات مرور أو tokens في Git أو التقرير. الأدلة محلية خارج Git في `.phase6/staging-device-20261124/owner-shop-picker.png` وXML، و`.phase6/staging-identity-check.json` و`.phase6/staging-build-current.json`.

هذا إثبات تثبيت وإقلاع ودخول واختيار محل، وليس فحصًا شاملًا لكل أعمال الإدارة. بقيت حماية APIs الإدارة غير المرحّلة قائمة؛ التطبيق لا يثبت اكتمال عمليات المخزون والمحاسبة أو قناة رد موظفي الدعم في وضع Platform. يجب تنفيذ وربط المسارات المخولة وفحصها قبل اعتبارها متاحة تجاريًا. لا اتصال ببيانات Doctor Bike أو تعديل على قواعدها؛ الحسابان التجاريان هنا مصطنعان.
