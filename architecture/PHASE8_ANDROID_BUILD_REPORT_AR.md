# تسليم Android build2 بالرابط التجريبي الفعلي

**تحديث 24 نوفمبر 2026 — البيئة التجريبية جاهزة لفحص الهاتف:** أذن المستخدم صراحة برفع المنصة على `https://retail-platform.dr-bike.shop/` وتجهيز ثلاث قواعد جديدة فارغة فقط، بعد إنشائه الدومين والقواعد من hPanel. اكتملت التهيئة المعزولة و68 فحص HTTP داخليًا و77 فحص HTTPS فعليًا و6 فحوص روابط. بُني التطبيقان Android Debug 0.1.0/build2 من Store commit `6d77339` النظيف بالرابط الفعلي. بقي فحص الجهاز وروابط OS والوسائط الحقيقية؛ iOS لاحقًا. لا Push أو نشر Google Play أو استعمال لبيانات Doctor Bike. [تقرير الرفع والفحص الحالي](PHASE8_STAGING_DEPLOYMENT_REPORT_AR.md). هذا التصريح خاص بالبيئة الجديدة ويتقدم على منع الرفع التجريبي في اللقطات السابقة، دون توسيع إذن الاختبارات المحلية إلى قاعدة محفوظة أو السماح بلمس الاستضافة القائمة.

## ملفات Android الجديدة

كلاهما Debug arm64، 0.1.0/build2، مصدر Store `6d7733995fd71d487e768126ca49b1b4e40d3dc1` مع source_dirty=false، وبالبيئة `https://retail-platform.dr-bike.shop/`. build1 القديم يشير إلى platform.example ولا يستخدم لفحص الربط.

### Doctor Bike Preview

- الحزمة `com.retailplatform.preview.storea`.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/dabfffef-744b-4901-bb12-6c010bb079d8/store-a-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/store-a-preview/dabfffef-744b-4901-bb12-6c010bb079d8/manifest.json).
- الحجم 133,133,915 بايت؛ SHA256 `11cf21a6b201f0b70a7cc56f6e71ce44475a7d8f4f5ed698db7f48e12da8a1a7`.

### التميّز للاستيراد والتوزيع

- الحزمة `com.retailplatform.preview.altamayoz`.
- [APK](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/05ebe44e-37c9-473c-8fe9-bbb93a6e99ab/altamayoz-preview.apk)؛ [manifest](C:/flutter_projects/retail-platform-store-app/.phase8/altamayoz-preview/05ebe44e-37c9-473c-8fe9-bbb93a6e99ab/manifest.json).
- الحجم 135,402,251 بايت؛ SHA256 `98a86d0be61797d9fa09f1e0b4f1ace7a90f1d0dd0915709fa82cbdc3efae45a`.

تحقق aapt2 للاسم والحزمة والإصدار وprofile والشعار المضمّن، وتحقق apksigner من التوقيع، ثم أعيد حساب SHA256 للملفين. لا ترقية dependencies أو bypass لفحص Android. ظهرت تحذيرات التوافق المستقبلية المعتادة؛ اكتمل البناءان. قيمة checkout_enabled=false في manifest تحفظ ثابت لأداة البناء، ويقرأ التطبيق التشغيل الفعلي من bootstrap؛ فحص الخادم أثبت checkout=true للمتجرين.

التصميم لم يتغير. Rive/SVG وكود splash.dart لدكتور بايك مطابقون للأصل؛ PNG التميّز مطابق للمرفق byte-for-byte، SHA256 `56d72172933d9b84515c1563d8a94111f61b4c7ea0b1f87067dabbaaa75600ca`. الريبو الأصلي Laravel بقيab799fa، والإدارة471c3afb، والمتجرbca71c6 مع android/build/ غير المتتبع السابق فقط.

## التالي على الهاتف

صل الهاتف وفعّل USB debugging ووافق على نافذة الثقة؛ يجب أن يظهر device في ADB. نثبت التطبيقين بجانب الأصل دون مسح بياناته، ثم نفحص البداية والواجهة والشراء/الأدوار والحدود والعزل، والصور الفعلية والفيديو والروابط وإعادة التشغيل والتخزين المشفر، وفق PHASE8_ANDROID_DEVICE_CHECKLIST_AR.md. لا تثبيت أو فحص جهاز في هذه الدفعة. لا نشر Play/AAB أو نقل Doctor Bike أو تكاملات المرحلة9.
