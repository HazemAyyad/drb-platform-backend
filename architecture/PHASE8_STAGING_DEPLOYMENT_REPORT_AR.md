# تسليم بيئة المرحلة 8 التجريبية ونسخ Android

24 نوفمبر 2026. **بدأ فحص الجهاز؛ هذا التقرير يسجل رفع build2، واستبدلته على الهاتف نسختا build3. المرحلة8 لا تزال قيد الفحص.**

**تحديث 24 نوفمبر 2026 — بدأ فحص Android الفعلي:** ثبتت نسختا build3 من Store commit `460e2be` النظيف بجانب الأصل، مع استعادة الحسابات واعتماد Android لروابط الدومين. نجح الشراء والإلغاء التجريبيان على Doctor Bike Preview في build2، وحد الكمية وسعر الجملة في المتجرين، وتبديل الدور واللغات على التميّز. أصلح قفل طلبات البداية على الخادم من Backend `356fa876`، وأزيل الشعار المقصوص المكرر في نافذة بدء Android دون تغيير سبلاش Flutter. تبقى فحوص الوسائط والأذونات والانقطاع والروابط السلبية؛ المرحلة8 غير مغلقة. iOS لاحقًا. لا Push أو نشر Play أو بيانات Doctor Bike. [نتائج الجهاز والباقي](PHASE8_ANDROID_DEVICE_REPORT_AR.md).

أذن المستخدم برفع البيئة الجديدة وتجهيز قواعدها الفارغة، وطلب عدم لمس أي بيانات قائمة على الاستضافة. أنشأ الدومين والقواعد من hPanel. لا حاجة إلى GitHub للرفع المباشر؛ لا remotes في الريبوهات الجديدة ولا Push. الإدارة تظل موحدة، ولكل محل تطبيق متجر مستقل. Android أولًا وiOS مؤجل.

الدومين: [retail-platform.dr-bike.shop](https://retail-platform.dr-bike.shop/). جذر الويب الوحيد `/home/u227071417/domains/dr-bike.shop/public_html/retail-platform` يحوي البوابة وhtaccess مع إبقاء default.php السابق؛ التطبيق والأسرار والوسائط خارج public_html تحت `/home/u227071417/retail-platform-staging`.

إصدار تطبيق Laravel المرفوع `9cd6ddaa8c440b9704ff2464ccb93a52fd4ff33c`، وبوابة الويب المصححة من `9ea78e52c1820a85bf7c45ce3e7bf862e41aca5c`. كوميتات أدوات التهيئة والتقارير اللاحقة منفصلة عن كود التطبيق المرفوع. مجلد التطبيق الخاص: `/home/u227071417/retail-platform-staging/releases/20261124T083121Z-9cd6ddaa8c44-96485cd2`.

## قواعد جديدة فقط

| الدور | القاعدة والمستخدم المخصص | الحالة المثبتة |
|---|---|---|
| الإدارة المركزية | `u227071417_rp_central` | بدأت صفر جداول؛ 6 migrations، ثم 24 جدولًا مع علامة الهوية |
| Doctor Bike Preview | `u227071417_rp_bike` | بدأت صفر جداول؛ 455 migrations، ثم 303 جداول مع علامة الهوية |
| التميّز Preview | `u227071417_rp_tamayoz` | بدأت صفر جداول؛ 455 migrations، ثم 303 جداول مع علامة الهوية |

فُحصت القواعد الثلاث قبل أول DDL، ثم رُبط كل مخطط بعلامة ملكية وmanifest خاص. استُخدم المستخدم المخصص مع اسم قاعدة محدد في كل اتصال؛ لا حساب إدارة قواعد أو GRANT أو CREATE DATABASE أو قراءة .env قديم. شُغلت migrations داخل السياق المقابل فقط وTenantBaselineSeeder المخصص؛ لم يُشغّل DatabaseSeeder القديم أو migrate:fresh أو استيراد SQL.

مفتاح التطبيق جديد وخاص بالمنصة؛ connection_config للمتاجر مشفر به، والاتصال التشغيلي الافتراضي بلا بيانات دخول ومحجوب خارج TenantContext. أسرار القواعد في ملف المستخدم المحلي الخاص `C:/Users/Hazem/.ssh/retail-platform-staging-databases.json`، وحسابات الفحص العشوائية في `C:/Users/Hazem/.ssh/retail-platform-staging-access.json`، خارج Git والتقارير. لا كلمة مرور أو token في هذا المستند.

## بيانات الفحص

- Doctor Bike Preview: UUID `11111111-1111-4111-8111-111111111111`، slug `store-a`.
- التميّز: UUID `33333333-3333-4333-8333-333333333333`، slug `altamayoz`.
- لكل محل 5 منتجات تحمل وصفًا وصورًا مكتوبًا عليها DEMO، و3 حسابات: تجزئة، جملة، ودوران. المنتجات بأرقام متصادمة لإثبات العزل، وبأسعار مختلفة للمحلين. هذه ليست منتجات أو أرصدة أو صور دكتور بايك.
- العينات تغطي حد شراء 5، ودخول سعر الجملة من 10 للجميع أو للحساب المعتمد، ومنتج تجزئة فقط وجملة فقط. حد5 يقبل5 و6، وشرط10 يقبل10 و11 عند الأهلية.
- أنشأت الفحوص طلبات مصطنعة ثم ألغتها قبل التسليم؛ قد تظهر في تاريخ الحساب التجريبي. لا طلب حقيقي أو إرسال ناقل أو دفعة أو فاتورة واردة مستوردة. بقي stock المنتج الأول250 وعادت الحجوزات إلى صفر في الفحص الداخلي.
- إعدادات البريد array، وFirebase بلا حساب خدمة، وShiply معطل، ولا workers أو scheduler أو عمليات تخص تطبيقات الاستضافة القائمة.

## الأدلة المنفذة

- 68 فحصًا عبر HTTP kernel الحقيقي قبل فتح البوابة، ثم77 عبر HTTPS الفعلي مع تحقق TLS ومنع redirects للحسابات، ونجحت جميعها. شملت البداية والرئيسية والكتالوج والصورة، الدخول والأدوار، حد الكمية وتسعير5/6/10/11، quote/confirm/replay، الإلغاء/replay، رفض token أو header لمحل آخر، وحجب المسارات الخاصة.
- نجحت6 فحوص HTTPS لاحقة: assetlinks، وصفحتا منتج مربوطتان بـslug وUUID، ورفض UUID المخالف والUUID المفقود والمسار الخاص. URL المنتج يتطلب `?store_id=<UUID>`؛ header وحده لا يكفي لصفحة المتصفح.
- assetlinks على `/.well-known/assetlinks.json` يعود200 دون redirect، ويطابق بصمتي التوقيع المستخرجتين من APK الفعليين عبر apksigner. اعتمد Android الدومين لاحقًا على الجهاز للمتجرين؛ تفاصيل build3 في تقرير الجهاز. لا ربط بحزمة Doctor Bike المنشورة.
- أصلحت أسماء3 قيود FK تجاوزت حد MySQL64، مع استكمال جدول الدعم الفارغ بصورة إضافية دون حذف. نجح فحص SQL الفعلي لـ12 migration دون PDO، و27 اختبار RAM للدعم/التقييمات/الصور مع9,922 assertion. اختبارات حماية الرفع6 ناجحة، وأداة بناء المتجر4 ناجحة. نتائج209/81604 و603+1 المؤجل الواردة بالتقرير المحلي هي الدفعة السابقة، وليست إعادة تشغيل اليوم.
- أظهر الفحص الداخلي السريع اتصال PDO2002/Operation not permitted بصورة متقطعة. جرى تهدئة أداة الفحص بمقدار250ms بين الطلبات وتنظيف request scope؛ نجحت الحالات الداخلية كاملة و77 طلب HTTPS. لم تُغيّر حدود الاستضافة أو يُضف تجاوز TLS/DB. هذه فحوص وظائف، وليست إثبات اختبار تحميل.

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

## خطة الهاتف عند تسليم build2 — تاريخية

صل الهاتف وفعّل USB debugging ووافق على نافذة الثقة؛ يجب أن يظهر device في ADB. نثبت التطبيقين بجانب الأصل دون مسح بياناته، ثم نفحص البداية والواجهة والشراء/الأدوار والحدود والعزل، والصور الفعلية والفيديو والروابط وإعادة التشغيل والتخزين المشفر، وفق PHASE8_ANDROID_DEVICE_CHECKLIST_AR.md. لا تثبيت أو فحص جهاز في هذه الدفعة. لا نشر Play/AAB أو نقل Doctor Bike أو تكاملات المرحلة9.


## تحديث الجهاز وتصحيح الخادم

رُفع runtime patch من Backend `356fa876` إلى ملفي StoreOperationLock وStorefrontAccess فقط في الإصدار الخاص الحالي بعد تحقق hashes ونسخة احتياطية خاصة. عولج تعارض طلبات البداية المتزامنة، ونجحت9 طلبات تحقق ثم6 للمتجرين مع الهوية. السجل الأساسي source_revision يبقى `9cd6ddaa` وruntime_patches يسجل التصحيح؛ لم تُعد migrations أو import.

ثبتت نسختا build3 من Store `460e2be` وأزيل الشعار المقصوص من نافذة Android، دون تغيير السبلاش الأصلي أو PNG المرفق. [تقرير الجهاز الحالي](PHASE8_ANDROID_DEVICE_REPORT_AR.md) و[ملفات build3](PHASE8_ANDROID_BUILD_REPORT_AR.md) هما مرجع الاستكمال؛ فقرة خطة build2 أعلاه لا تنفي النتائج الأحدث.
