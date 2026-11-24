# تسليم Android build3 وتصحيح نافذة البداية

**تحديث 24 نوفمبر 2026 — بدأ فحص Android الفعلي:** ثبتت نسختا build3 من Store commit `460e2be` النظيف بجانب الأصل، مع استعادة الحسابات واعتماد Android لروابط الدومين. نجح الشراء والإلغاء التجريبيان على Doctor Bike Preview في build2، وحد الكمية وسعر الجملة في المتجرين، وتبديل الدور واللغات على التميّز. أصلح قفل طلبات البداية على الخادم من Backend `356fa876`، وأزيل الشعار المقصوص المكرر في نافذة بدء Android دون تغيير سبلاش Flutter. تبقى فحوص الوسائط والأذونات والانقطاع والروابط السلبية؛ المرحلة8 غير مغلقة. iOS لاحقًا. لا Push أو نشر Play أو بيانات Doctor Bike. [نتائج الجهاز والباقي](PHASE8_ANDROID_DEVICE_REPORT_AR.md).

مصدر النسختين `460e2be71e239fa315a97515088b35ad407a2fef` نظيف، البيئة `https://retail-platform.dr-bike.shop/`. نجح pub get المقيد بالقفل وبناء Debug arm64 والتحقق من الهوية والشعار وSHA256. لا تغيير dependencies أو تجاوز TLS أو فحص Android. build2 السابق موثق في تقرير الرفع كأثر تاريخي؛ build1 على platform.example قديم.

### store-a-preview

- الحزمة `com.retailplatform.preview.storea`؛ Android Debug arm64 0.1.0/build3.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/5edbbadf-a9ee-4bcb-95a2-89d5c97e62bd/store-a-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/5edbbadf-a9ee-4bcb-95a2-89d5c97e62bd/manifest.json).
- SHA256 `f7038e6abfe0f4a291bbe17430a4274230b1fcf9c9b2935df9c6e5db5a1bd96e`؛ الحجم 133,134,576 بايت.

### altamayoz-preview

- الحزمة `com.retailplatform.preview.altamayoz`؛ Android Debug arm64 0.1.0/build3.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/b4d9f730-5b14-4666-b57a-864bfab5bb73/altamayoz-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/b4d9f730-5b14-4666-b57a-864bfab5bb73/manifest.json).
- SHA256 `c8dff6d2f05390bc461a96676a71bd66a562cfa2fe055610f20757c1c083ee87`؛ الحجم 135,402,768 بايت.

التغيير يزيل الشعار المقصوص المكرر في نافذة Android فقط، ويُبقي أيقونة الهاتف وسبلاش Flutter. ثبت التطبيقان كتحديث يحفظ بيانات التجربة؛ نجح بدء الرئيسية واستعادة الحسابين، وAndroid يثبت domain verified لكليهما، وفتح رابط المنتج الصحيح في كل تطبيق. التوقيع نفسه المعتمد في assetlinks.

ملفات splash.dart وRive وSVG لدكتور بايك مطابقة للأصل، وشعار التميّز مطابق للمرفق دون إعادة رسم. يبقى تقرير الجهاز مرجعًا للحالات المثبتة وغير المنفذة؛ لا Play أو iOS أو نقل بيانات Doctor Bike.
