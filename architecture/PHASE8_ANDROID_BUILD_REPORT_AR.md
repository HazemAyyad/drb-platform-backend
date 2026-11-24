# تسليم البناء المحلي — المرحلة 8

24 نوفمبر 2026. **اكتمل التنفيذ والفحص والبناء المحليان. تبقى بوابة الخادم التجريبي وHTTPS والجهاز؛ المرحلة 8 لا توصف بأنها مجرّبة حيًا قبل ذلك.** المستخدم قرر تجهيز الدومين ورفع الشغل بعد الانتهاء المحلي. لا رفع أو Push أو نقل بيانات أو تثبيت هاتف في هذه الدفعة، وiOS مؤجل صراحة.

## الملفات الناتجة

نسختا Debug Android arm64، الإصدار0.1.0/build1، من Store commit `cef3630a36b0018237e9f21747daab854648e518` مع `source_dirty=false` لكليهما. الكوميتات التالية لهذا المعرف توثق تسليم البناء فقط ولا تغير كوده. المصدر المرحلي منفصل لكل profile، دون تبديل الأصول أو الحزمة في checkout الأساسي.

### Doctor Bike Preview

- الحزمة: `com.retailplatform.preview.storea`.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/79acbf40-b379-4614-8df0-00c125d14ab2/store-a-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/79acbf40-b379-4614-8df0-00c125d14ab2/manifest.json).
- الحجم: 133,134,035 بايت.
- SHA256: `d966b4231c4f38f5825fbe7501a0d2a95ca1933a2a0b6fde6e99a4595aa1cf43`.

### التميز للاستيراد والتوزيع

- الحزمة: `com.retailplatform.preview.altamayoz`.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/75495836-0c48-4b5c-94d8-9a5038a8e504/altamayoz-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/75495836-0c48-4b5c-94d8-9a5038a8e504/manifest.json).
- الحجم: 135,402,255 بايت.
- SHA256: `64c058eefa9787f36d7ed56d931c4d47f7c07f8d8a4cc0e9e74adbebd156e608`.

## التحقق الفعلي

- نجح assembleDebug للنسختين بالتسلسل، ثم فحص aapt2 للاسم والحزمة والإصدار ومطابقة profile والشعار المضمّن. تحققت بصمات APK مرة أخرى مستقلة عن خطوة النسخ.
- APK التميز يحوي PNG المرفق نفسه byte-for-byte. APK Doctor Bike Preview يحوي Rive والشعار الأصليين byte-for-byte؛ كود splash.dart مطابق للأصل كذلك. الحزمتان مختلفتان عن بعضهما وعن Doctor Bike المنشور.
- لم يتغير pubspec.lock ولم تستخدم ترقية dependencies أو bypass لفحص أدوات Android. ظهرت تحذيرات توافق مستقبلية AGP/Kotlin وSDK XML وdeprecated APIs؛ لا أخطاء بناء. هذه نتيجة Debug وليست فحص AAB أو توقيع Play أو Release.
- Backend:209 اختبارات /81604 assertion ناجحة في RAM فقط. Store:603 اختبارات ناجحة وواحد HTTP حي مؤجل، ثم6 حالات Home بعد تحميل خط العملة الحقيقي للمصدّر. أدوات البناء:4 اختبارات ناجحة. راجع `PHASE8_LOCAL_QA_REPORT_AR.md` والتقارير التفصيلية.

## ما تفعله هذه النسخ الآن

المدخل الحقيقي `catalog_main.dart` والقدرات الجديدة مضمّنة، لكن profiles تشير إلى `https://platform.example/` التوضيحي. لذلك لا يوجد حساب أو كتالوج أو طلب حي يمكن الادعاء بفحصه على هذا الرابط. metadata تبقي `checkout_enabled=false` و`domain_associations_verified=false` و`installed_or_device_verified=false`، حتى مع وجود capability في الكود. لا بيانات Doctor Bike ولا Firebase أو API قديم يبدأ بدل المصدر غير المتاح.

بعد تجهيز الدومين: اعتمد HTTPS وUUID/slug لمتجرَي تجربة مصطنعَين، وإعداد الباكند المعزول وأعلامه ومخططه ضمن تصريح البيئة الجديدة؛ ثم حدّث environment في profiles، وابنِ APK جديدين بالرابط الفعلي، ثم نفّذ `PHASE8_ANDROID_DEVICE_CHECKLIST_AR.md`. لا تستخدم هذين APK كإصدار Google Play ولا كدليل اتصال بخادم. موافقة DB tests الحالية للذاكرة فقط لا تتحول إلى إذن تلقائي لقاعدة محفوظة أو بيانات Doctor Bike.

هذه آخر بوابة محلية مطلوبة قبل عمل الدومين والرفع التجريبي الذي اختاره المستخدم. لا إغلاق مصطنع لفحص الجهاز أو HTTPS، ولا انتقال إلى تكاملات9 أو نقل/نشر10 دون نطاقها المصرح به.
