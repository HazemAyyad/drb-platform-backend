# تسليم Android build5 — ملفات بناء مؤقتة على F

**تحديث 24 نوفمبر2026 — اكتملت دفعة الفحص الأساسية على الجوال:** النسختان الحاليتان build5 من Store `c26a689` النظيف، مثبتتان بجانب الأصل. نجح الطلب والإلغاء في المتجرين، واستعادة تأكيد مقطوع قبل HTTP دون تكرار، وسلة ضيف دون شبكة ودمجها الصريح، ورفع وعرض الصور الخاصة، والفيديو والتقديم وfullscreen، وروابط المنتج والاستعادة والعزل. تبقى مصفوفة الحالات الطرفية المسجلة في تقرير الجهاز؛ لا نعلن إغلاق8 بالكامل. البناء المؤقت على F والكود وGit على C. iOS لاحقًا، ولا Push أو Play أو بيانات Doctor Bike. [النتائج والباقي](PHASE8_ANDROID_DEVICE_REPORT_AR.md).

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
