# تسليم Android build6 — إغلاق المرحلة8

**إغلاق المرحلة8 —24 نوفمبر2026:** اكتمل نطاق Android التجريبي: التطبيقان المستقلان build6 مثبتان ومتحقق من بصماتهما وروابطهما، والإدارة الموحدة build69 تحفظ سياسة البيع والكميات فعليًا. اكتملت رحلات الشراء والعزل والصور والفيديو والروابط والحملة، وحالات تغير السعر والمخزون والنشر والصيانة وانتهاء الجلسة والرفع القابل للإعادة. نجحت224 حالة Backend RAM/85,429assertion و1047 اختبار متجر، مع إعادة فحص العرض المتأثر بعد التصحيح علىbuild6. التصميم وسبلاشDoctor Bike محفوظان، والمشاريع الأصلية لم تتغير. iOS لاحقًا بقرار المستخدم؛ لاGitPush أوPlay أو نقل بيانات فعلية. التالي المرحلة9. [تقرير القبول النهائي وحدوده](PHASE8_FINAL_ACCEPTANCE_AR.md).

المصدر التنفيذي للمتجرين `1f48e6251ddc6934efec560dd00eb1834c58efb3` نظيف؛ الكوميت اللاحقd6a4b78 يخص استقلال اختبارات الروابط فقط. Debug arm64 و0.1.0/build6. نجح تطابق profile وaapt2 والتوقيع وبصمةbase.apk المثبت، واعتماد الدومين للتطبيقين؛ لم تتغير بصمات التطبيقين الأصليين. المصدر وGit علىC، ونسخ البناء المؤقتة علىF.

## store-a-preview

- الحزمة `com.retailplatform.preview.storea`؛ المحل `11111111-1111-4111-8111-111111111111`.
- [APK](F:/retail-platform-build-cache/store-a-preview/93d6c376-f079-41c9-8b16-7c73bfd2fbb6/store-a-preview.apk)؛ [manifest](F:/retail-platform-build-cache/store-a-preview/93d6c376-f079-41c9-8b16-7c73bfd2fbb6/manifest.json).
- SHA256 `cfd3c7f7dcdec47575239187f5f08420b53344b81eb60eeafe1991f2deedd761`؛ الحجم133,135,716 بايت.

## altamayoz-preview

- الحزمة `com.retailplatform.preview.altamayoz`؛ المحل `33333333-3333-4333-8333-333333333333`.
- [APK](F:/retail-platform-build-cache/altamayoz-preview/9ae5dea5-1459-4562-bff9-a8394ac6472a/altamayoz-preview.apk)؛ [manifest](F:/retail-platform-build-cache/altamayoz-preview/9ae5dea5-1459-4562-bff9-a8394ac6472a/manifest.json).
- SHA256 `6a12f7eabc8f12b6653851ffabdf15bb811cc25fd737710e173c2975004acfc1`؛ الحجم135,403,688 بايت.

شهادةDebug SHA256: `6b4e3645fc16884962bbe67b0474ea2de48e8c19f5811640d6f18ad1588cb804`. لا استخدام لشهادةTLS بديلة، ولا إصدارRelease أورفعPlay. تحذيراتGradle/Kotlin الحالية لم تمنع البناء ولم نغيّر dependencies.

الإدارة الموحدة1.0.0/build69 مثبتة أيضًا؛ [تقريرها ونتائج حفظ المالك](PHASE8_STAGING_ANDROID_ADMIN_AR.md).

## سجل بناءbuild5 السابق

# تسليم Android build5 — ملفات بناء مؤقتة على F

سجل تاريخي للبناء السابقbuild5؛ معلومات الإصدار الحاليbuild6 أعلاه.

مصدر النسختين `c26a68913e8d32a21d008e62364dd88f349a7236` نظيف؛ Debug arm64 و0.1.0/build5، البيئة `https://retail-platform.dr-bike.shop/`. نجحت هوية aapt2 والـprofile والشعار وSHA256، والتوقيع نفسه في assetlinks. ثبت التطبيقان كتحديث بجانب الأصل؛ build4 وbuild3 في التقارير السابقة آثار تاريخية.

### store-a-preview

- الحزمة `com.retailplatform.preview.storea`؛ Debug arm64، 0.1.0/build5.
- [APK](F:/retail-platform-build-cache/store-a-preview/7a0edc87-b2ed-4818-9325-8d51e8b345f4/store-a-preview.apk)؛ [manifest](F:/retail-platform-build-cache/store-a-preview/7a0edc87-b2ed-4818-9325-8d51e8b345f4/manifest.json).
- SHA256 `84071fde2f30f461eb1352bff18efb93b1790455b0f46eb4cd89747874e925f5`؛ الحجم 133,134,852 بايت.

### altamayoz-preview

- الحزمة `com.retailplatform.preview.altamayoz`؛ Debug arm64، 0.1.0/build5.
- [APK](F:/retail-platform-build-cache/altamayoz-preview/9e5ac3cb-48fa-4587-9a7e-dfdb33ad869f/altamayoz-preview.apk)؛ [manifest](F:/retail-platform-build-cache/altamayoz-preview/9e5ac3cb-48fa-4587-9a7e-dfdb33ad869f/manifest.json).
- SHA256 `86894b01461681bcf4147eeb0f55724c60ff6a09a4921f6bf8327cbc6ad40fce`؛ الحجم 135,402,944 بايت.

المشروع وGit في `C:/flutter_projects/retail-platform-store-app`؛ الأمر يستعمل `--output-root F:/retail-platform-build-cache` فقط للنسخ المؤقتة والـAPK. إعدادات Android/Flutter العامة قد تستهلك C، ولم تُنقل كل كاشات الأدوات. لم يُنقل المشروع أو يُمسح الكود.

build5 يشمل إزالة شعار Android المكرر، وتصحيح خروج الحساب وترجمة cancel/login-required. لا تغيير splash.dart أوRive/SVG الأصليين ولا PNG المرفق. لا TLS bypass أو ترقية dependencies. إثبات الجهاز وحدوده في تقرير النتائج؛ لا iOS أوPlay أوPush.

## الإدارة الموحدة — تثبيت HTTPS في24 نوفمبر2026

أضيف بناء مستقل للإدارة1.0.0/build68 من المصدر النظيفe51e5a7، بحزمة `com.retailplatform.admin` والرابط التجريبي الفعلي. نجح البناء والتثبيت والتحقق من بصمة APK المثبت، ثم دخول المالك وعرض المحلين على الجوال. لم يتغير كود الواجهة/السبلاش، وبقيت التطبيقات الأصلية ببصماتها السابقة. [APK وmanifest وحدود الفحص](PHASE8_STAGING_ANDROID_ADMIN_AR.md). إصدارا متجر العملاء ما زالا build5؛ لا بناء جديد لهما بسبب اختبارات الصور المضافة فقط.
