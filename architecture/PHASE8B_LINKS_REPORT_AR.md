# المرحلة 8ب — روابط المنتجات وهوية تطبيق المحل

التاريخ: 22 نوفمبر 2026. استكمال محلي في Backend وStore الجديدين بعد الدعم النصي. المرحلة 8 ما زالت مفتوحة؛ [قائمة الإغلاق والفجوات](PHASE8_EXIT_CHECKLIST_AR.md) هي المرجع لما بقي، وليست الروابط وحدها شرط الإغلاق.

## الرابط والقراءة العامة

الصيغة الحالية: `https://platform.example/s/{slug}/products/{listing_id}?store_id={store_uuid}`. الدومين مثال مصطنع؛ الرابط الفعلي يولد من بيئة ملف البناء الثابتة. الرقم هو listing ID، ولا يفترض مساواته بـproduct ID. UUID يمنع تفسير رابط قديم على أنه يخص محلًا آخر عند إعادة استعمال slug.

- أضيف GET `/api/platform/public/stores/{slug}/products/{listing}`، بجانب bootstrap/catalog. يستخدم StorefrontAccess وStoreCatalogQuery وStorefrontReadBatch وPublicStoreProduct نفسها؛ قراءة فقط بلا زيادة view count أو إنشاء طلب/جلسة/سلة. UUID في X-Store-ID يطابق المحل المحلول؛ bearer غير مقبول.
- تعود `schema_version=1` وstore وitem بنموذج التجزئة الموجود: لا تكلفة أو wholesale أو حقول إدارة أو مسارات ملفات غير معزولة. نفس شروط النشر والجاهزية والظهور والصيانة والاشتراك والتصفح للضيف. المنتج المحذوف/المخفي/المحظور أو المفقود لا يفتح.
- صفحة المتصفح `/s/{slug}/products/{listing}` تتطلب UUID صريحًا في query وتتحقق من تطابقه مع slug، دون تخمين محل أو توجيه تلقائي إلى تطبيق آخر. تعرض الاسم والوصف وسعر التجزئة والتوفر واسم المحل فقط؛ لا web checkout أو رابط تنزيل وهمي. أسعار المتغيرات من أقل سعر فعلي، والمحتوى HTML escaped.
- الصفحة GET فقط، وتستثني StartSession وShareErrorsFromSession وPreventRequestForgery من route المحدد لأنها صفحة عامة بلا كتابة أو forms أو cookies. باقي الحراس كما هي؛ كل الوصول إلى بيانات المحل داخل المعاملة read-only. لا توسيع لأي مسار Legacy في وضع المنصة. CSP يمنع scripts وframes، والرد no-store ولا يضيف cookies.

## Flutter

StoreProductLinkPolicy تقبل HTTPS من نفس host/port/base path، ونفس slug وUUID، ومعرفًا موجبًا آمنًا فقط. ترفض المحل/البيئة الآخرَين، وcredentials وfragments وqueries الزائدة/المكررة والترميز والمسارات الملتبسة. لا تغيير للمحل أو account أو token ولا فتح خارجي آلي يعيد توجيه التطبيق.

StorefrontProductLinks تستقبل الرابط الأول وstringLinkStream من app_links 7.0.0 المثبتة، وتنتظر bootstrap وظهور الصفحة بعد السبلاش. الروابط المتكررة لا تكدس sheets، والرابط الحي الأحدث لا يستبدل برابط إقلاع وصل متأخرًا. تغير جيل reader يهمل نتيجة قديمة؛ فشل الشبكة/الهوية/المنتج لا يستعمل catalog cache أو Legacy fallback.

المنتج يفتح في showStorefrontProduct الموجود بنفس الثيم والمكونات، مع السلة/الدعم المقيدين بجلسة المحل. أضيف «نسخ رابط المنتج» كزر من مكونات Store في التفاصيل والمفضلة؛ الرابط عام ولا يحتوي توكنًا أو بيانات زبون. رسائل عدم التوافق لا تعرض URL خامًا أو تحاول متجرًا بديلًا. النصوص الجديدة بالعربية والإنجليزية والعبرية.

التصميم والسبلاش الأصليان لـDoctor Bike محفوظان. سياسة legacy_splash تختص بالعرض فقط؛ لا تمنح صلاحية استقبال روابط قديمة. كل محل آخر بهوية بنائه وأصوله، وتطبيق الإدارة موحد دون تغيير.

## توافق Doctor Bike

روابط `https://dr-bike.shop/store/products/{product_id}` و`doctorbike-store://products/{product_id}` اختيار صريح عبر boolean `doctor_bike_legacy_links` في ملف البناء، وافتراضيه false، مع capability من bootstrap مرتبطة بـ`PLATFORM_STOREFRONT_LEGACY_LINK_STORE_ID` الصريح على الخادم.

GET `.../legacy-products/{product}` لا يعمل إلا لنفس UUID المعين، ويحول product ID إلى listing واحد مؤهل وغير ملتبس داخل DB ذلك المحل. لا طلب لخادم Doctor Bike الأصلي أو قراءة بياناته، ولا افتراض أن الأرقام متساوية. النسخ الأخرى لا ترث الروابط بمجرد تشابه الاسم أو السبلاش. المسار القديم في مدخل التطبيق Legacy بقي دون تعديل وفحصت اختباراته أيضًا. التفعيل الحقيقي والربط بـDoctor Bike يحتاجان مسار النقل المصرح به؛ الحقل فارغ حاليًا.

## إعدادات Android وiOS

مصنع النسخ يولد داخل نسخة المصدر المعزولة intent filter بـHTTPS وhost محدد وpathPrefix خاص بـ`/s/{slug}/products/` مع autoVerify. تزال فلاتر Doctor Bike الموروثة، ولا تضاف إلا عند opt-in الصريح. لا فلتر شامل لكل محلات الدومين. التطبيق نفسه يتحقق أيضًا من UUID لأن فلاتر OS ليست تفويضًا للبيانات.

تجهز associated-domains entitlements لهوية iOS وhost الخاصين بالنسخة. يبقى `#error` المانع للبناء في iOS المولّد حتى تجهيز الأصول والتوقيع والقدرات وفحصها على macOS/Xcode؛ هذه ليست نسخة iOS جاهزة.

أضيف `tool/store_link_associations.py` في Store، يأخذ registry عامًا مضبوطًا: ملف profile داخل المستودع، بصمات SHA-256 العامة، وApple App ID prefix أو null. يولد assetlinks.json وapple-app-site-association محليًا حسب host، مع app IDs ومسارات وUUIDs منفصلة. يرفض تكرار المحل/هوية التطبيق، والمسارات المتداخلة، وأكثر من مالك لروابط Doctor Bike القديمة، والحقول المجهولة ومفاتيح التوقيع. لا shell أو نشر أو شبكة أو قراءة keystore.

مثال مصطنع غير متتبع أُنتج تحت Store `.phase8/link-associations/b9a81756-9cec-4347-8073-e67b431c3767/`؛ بصمات AA/BB وEXAMPLE001/002 أمثلة فقط، لا شهادات صالحة للنشر. كل مخرج يحمل UNVERIFIED.txt، وmetadata البناء تبقي domain_associations_verified=false. نسخ preview تبقى عرض هوية؛ تشغيل الروابط الوظيفي من مدخل catalog.

يحتاج التحقق الحقيقي تسليم الملفات على HTTPS للدومينات المعتمدة والشهادات الصحيحة وفحص OS. المراجع الأولية التي روجعت أثناء التنفيذ: [Android intent filters](https://developer.android.com/training/app-links/add-applinks)، [Android associations](https://developer.android.com/training/app-links/configure-assetlinks)، [Apple associated domains](https://developer.apple.com/documentation/xcode/supporting-associated-domains). لا نشر لهذه الملفات في هذا الجزء، ومسارات .well-known القديمة في وضع المنصة لم تفتح لتعطي إعدادات Doctor Bike بدل المنصة؛ يقدم المشغل ملفات الدومين الصحيحة عند تفويض البيئة.

## الفحص والحدود

نجح **68 اختبار Backend /19762 assertions** عبر phpunit.phase8-memory.xml، منها 6 للروابط. Central وTenant DBs مصطنعة في RAM فقط، دون MySQL أو DB محفوظة أو dotenv أو SQL import أو بيانات Doctor Bike.

شمل الفحص محلين بنفس Product/Listing IDs وأسعار مختلفة، وlisting42 مقابل product1، وlegacy binding في محل واحد، والمنتجات المخفية/المحظورة، والسياق والتوكن والأعلام، وصفحة عامة بلا cookies، وHTML escaping وأسعار المتغيرات. صدر عقد JSON مصطنع من Laravel تحت test/fixtures في Store.

نجح **130 اختبار Flutter**: 109 السابقة و14 عقد/حالة جديدة و2 Widgets للروابط، و5 اختبارات لمسار Doctor Bike القديم أضيفت إلى النطاق. Widget على 320 و800 يفتح رابط الإقلاع بعد bootstrap في نفس product sheet، وينسخ الرابط، ويرفض رابط محل آخر دون lookup أو تبديل reader. بقيت goldens للتصميم والسبلاش ناجحة دون تحديث المراجع. التحليل المحدد بلا ملاحظات وPint ناجح.

نجحت **7 اختبارات Python** للبناء وملفات الربط، تشمل Android filters/هوية iOS المجهزة، وpaths وUUIDs الخاصة بكل محل، ورفض الشهادات والمدخلات والتداخل، وفصل opt-in القديم عن السبلاش. هذه فحوص materialization وعقد، وليست APK جديدًا أو تحقق OS.

أعلام read السابقة و`PLATFORM_STOREFRONT_LINKS_ENABLED` معطلة افتراضيًا. لا تغيير إعداد تشغيل، ولا migration جديدة لهذا الجزء، ولا APK/تثبيت أو iOS/Release أو Push أو نشر. النسخ الأصلية وإدارة المنصة لم تعدل. لا يغلق هذا بوابة 8 أو فجوات وظائف الزبون؛ التالي الحساب والعناوين ثم الاستعادة والكوبون/الإلغاء، مع قائمة مستقلة لتجربة البيئة والدومين وAndroid/iOS.
