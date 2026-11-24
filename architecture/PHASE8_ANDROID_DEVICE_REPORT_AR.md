# نتائج فحص Android — المرحلة8 قيد الاستكمال

24 نوفمبر2026. هذه نتائج الجهاز، وليست إغلاقًا للمرحلة8. بيئة التجربة وحدها `https://retail-platform.dr-bike.shop/`؛ حسابات ومنتجات وطلبات مصطنعة. لا بيانات Doctor Bike أو ناقل أو دفع خارجي أو Push أو Google Play. Android أولًا وiOS مؤجل.

## الجهاز والنسخ

الهاتف المصرح في ADB: Xiaomi 2201117SI، serial `ZD4DMV5L7TEUQ45H`، Android13/API33، شاشة1080×2400. ثبت التطبيقان بـ`adb install -r` دون مسح بياناتهما أو استبدال التطبيق الأصلي `com.mahm.doctor_bike`.

مصدر النسختين الحاليتين `460e2be71e239fa315a97515088b35ad407a2fef`، و`source_dirty=false`، وprofile بالرابط الحقيقي. فحص aapt2 لهوية APK وprofile والشعار المضمن، ثم أعيد حساب SHA256.

### store-a-preview

- الحزمة `com.retailplatform.preview.storea`؛ Android Debug arm64 0.1.0/build3.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/5edbbadf-a9ee-4bcb-95a2-89d5c97e62bd/store-a-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/5edbbadf-a9ee-4bcb-95a2-89d5c97e62bd/manifest.json).
- SHA256 `f7038e6abfe0f4a291bbe17430a4274230b1fcf9c9b2935df9c6e5db5a1bd96e`؛ الحجم 133,134,576 بايت.

### altamayoz-preview

- الحزمة `com.retailplatform.preview.altamayoz`؛ Android Debug arm64 0.1.0/build3.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/b4d9f730-5b14-4666-b57a-864bfab5bb73/altamayoz-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/b4d9f730-5b14-4666-b57a-864bfab5bb73/manifest.json).
- SHA256 `c8dff6d2f05390bc461a96676a71bd66a562cfa2fe055610f20757c1c083ee87`؛ الحجم 135,402,768 بايت.

## النتائج الفعلية

| الحالة | النتيجة وحدود الإثبات |
|---|---|
| تثبيت النسختين بجانب الأصل | نجح؛ هوية مستقلة لكل محل، بلا منتقي محلات |
| بدء Doctor Bike Preview | ظهر السبلاش الأصلي في دفعة build2؛ build3 أعاد فتح الرئيسية واستعاد حساب retail |
| شعار التميّز | PNG المرفق ظهر في onboarding في build2؛ بقي مطابقًا للمرفق حرفيًا داخل APK build3 |
| الشعار المقصوص قبل التطبيق | التقطت صورة فعلية له في نافذة Android قبل Flutter؛ أزيل تكرار الشعار في build3، مع نافذة بيضاء حتى أول إطار |
| حدود الكمية | المنتج1 يبدأ5 ولا ينقص عنها؛ الزيادة6 صالحة. ليست مضاعفات5 |
| تسعير الكمية | عند10: Doctor Bike Preview من100 إلى80 للوحدة؛ التميّز من120 إلى100. نتائج UI في build2 |
| تسجيل الدخول | حساب retail في Doctor Bike Preview وحساب dual في التميّز عبر UI، وبقيا بعد إغلاق العملية وإعادة التشغيل والترقية إلى build3 |
| تغيير الدور | اختيار الجملة من قائمة التميّز نجح، ثم فتح المنتج؛ عند إعادة التشغيل يعود الدور الافتراضي للتجزئة حاليًا. لا ندعي حفظ اختيار الدور |
| الطلب الفعلي على الجوال | build2، Doctor Bike Preview: عنوان محفوظ في نابلس، شحن20، دفع عند الاستلام، 5×100+20=520؛ أنشئ الطلب المصطنع4/0000004 وظهر نجاحه وتفاصيله |
| الإلغاء | ألغي الطلب4 من UI قبل التسليم، وظهرت الحالة ملغى وسجل الحدث. لا شحنة خارجية أو مال حقيقي |
| روابط OS | `pm get-app-links` أظهر verified للمتجرين في build3؛ رابط المنتج1 الدافئ فتح التطبيق الصحيح لكل محل مع UUID، ثم ظهر المحتوى الصحيح |
| التخزين | ملفات shared_prefs للنسختين: لا token بنمط rsc_ مكشوف، وFlutterSecureStorage يحتوي metadata للتشفير AndroidX. هذا فحص محدود وليس تدقيقًا كاملًا للتخزين |
| اللغات والثيم | فحص قائمة الحساب ar/en/he في التميّز وتغير RTL/LTR، ثم أُعيدت العربية. فُعّل الوضع الداكن وبقي مفتاحه مفعّلًا بعد إعادة التشغيل والترقية؛ لم تُفحص كل الشاشات بهذه الحالات |
| بدء الطلبات المتزامنة | بعد التصحيح:9 GET في3 دفعات نجحت200، ثم6 GET متزامنة للمتجرين نجحت200 مع تطابق UUID |

## التصحيحات المحفوظة

1. Backend `356fa8769383d7e5dfb849e6d66f8d6c03018f05`: كانت طلبات categories/catalog/home المتوازية تتنافس على GET_LOCK بانتظار0، فتظهر شاشة خطأ البداية رغم نجاح كل طلب منفرد. قراءة المتجر تنتظر حتى5 ثوانٍ؛ تبقى عمليات إدارة المحلات على الانتظار الافتراضي0. فشل الانتظار يعاد كخطأ متجر مضبوط409 بدل500. فحص وحدة3 حالات/7assertions دون PDO، وفحوص RAM للقراءة10/2090 نجحت. نشر الملفين فقط مع تحقق hashes ونسخة احتياطية خاصة؛ سجل التصحيح في runtime_patches دون ادعاء تغيير source_revision الأساسي أو إعادة migrations.
2. Store `460e2be`: أداة البناء كانت تضيف store_launcher إلى launch_background وإلى windowSplashScreenAnimatedIcon. أزيل الرسم من الخلفية القديمة، واستخدم drawable شفاف صريح لـAndroid12+ حتى لا يستبدله النظام بأيقونة المتجر. أيقونة الهاتف وسبلاش Flutter لم يتغيرا. نجحت5 حالات لأداة البناء، ثم بنيت النسختان وثبتتا وفحصت البداية والروابط. أصل splash.dart وRive وSVG مطابق لـdoctorbike_store، وPNG التميّز مطابق للمرفق.

مرجع سلوك القص الخاص بالنظام: [توثيق Android](https://developer.android.com/develop/ui/views/launch/splash-screen).

## أدلة محلية

الصور وXML والفيديو محفوظة خارج Git في `C:/flutter_projects/retail-platform-store-app/.phase8/device-20261124/`. أمثلة: `native-before-1.png`، `native-after-2.png`، `store-a-native-build3.png`، `store-a-build3-restarted.png`، `altamayoz-build3-restarted.png`، `store-a-cancel-dialog.png`، `store-a-canceled.png`، `altamayoz-role-selected-current.png`، `altamayoz-profile-en.png`، `altamayoz-profile-he.png`. فحص التخزين في `private-storage-verification.json` والقراءة المتزامنة في `concurrent-both-stores.json`. لا كلمات مرور أو tokens في التقرير أو Git.

## ما بقي لإغلاق8

- صورة Android فعلية للـavatar والدعم، إلغاء اختيارها ورفض الأذونات والخروج وتنظيف بيانات الحساب.
- MP4 صالح من مساحة متجر التجربة: تشغيل وإيقاف وseek وfullscreen وHTTP Range. لا تُعد صور DEMO أو fixture BMFF إثبات decoder.
- قطع التطبيق أثناء تأكيد الطلب واستعادة checkpoint دون إرسال تلقائي أو تكرار، وسلة ضيف offline ودمجها الصريح من UI مع إعادة المحاولة.
- روابط الاستعادة الباردة والدافئة والسياق المخالف/المنتج المخفي؛ تحقق OS وحده لا يغطي هذه الحالات.
- استكمال رحلة طلب التميّز، والحساب المعتمد وغير المعتمد عند الحدود9/10/11، والفحص المرئي للأقسام المتبقية وتكبير الخط واللغات والثيم على الشاشات الحساسة.

لم تتكرر شاشة خطأ البداية في إعادة فتح الحسابين الحالية بعد تصحيح القفل. تبقى الحالات أعلاه غير مثبتة على الجهاز، فلا تُعلّم المرحلة8 مكتملة.
