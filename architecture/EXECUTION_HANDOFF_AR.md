# الخطة التنفيذية لتحويل Doctor Bike إلى منصة متعددة المحلات

**الإصدار:** 1.1
**التاريخ:** 20 نوفمبر 2026؛ أصل الوثيقة 18 نوفمبر 2026
**الغرض:** وثيقة تنفيذ وتسليم تصلح للبدء في شات جديد دون الاعتماد على سياق المحادثة السابقة.

**قرار المستخدم المعتمد في 20 نوفمبر 2026:** التغيير يخص تطبيق متجر العملاء فقط: تطبيق مستقل لكل محل باسمه وأيقونته وصفحته على Google Play وApp Store. تطبيق الإدارة يظل واحدًا، والباكند مشترك مع عزل بيانات المحلات. كود المتجر مشترك، وتصدر منه نسخ مستقلة بإعدادات بناء لكل محل؛ لا نسخ كود أو repository منفصل لكل عميل.

**نقطة الاستكمال الحالية —23 نوفمبر2026:** طلب المستخدم إكمال كل المرحلة8 محليًا قبل فحص الهاتف، واعتمد Android أولًا وiOS لاحقًا. ربطت دفعة الأقسام/الفلاتر وقائمة الحساب الأصلية واللغة/الثيم والمعلومات والإشعارات وإجراءات الحساب، وجهزت هوية «التميز» بشعار PNG المرفق دون تعديل. [تقرير الدفعة](C:/laragon/www/retail-platform-backend/architecture/PHASE8B_CATALOG_ACCOUNT_REPORT_AR.md) و[قائمة الاستكمال الحية](C:/laragon/www/retail-platform-backend/architecture/PHASE8_COMPLETION_TASKS_AR.md). **التوضيح الجديد: التجزئة والجملة معًا، وحد أدنى لكمية بيع كل منتج يحدده صاحب المحل؛ مثال5 يعني5 أو أكثر وليس مضاعفات5.** اكتملت G26 محليًا في الخادم والمتجر والإدارة الجديدة، ثم G11/G07 لسلة الضيف والشراء المباشر؛ راجع تقريري PHASE8B_MINIMUM_QUANTITY_REPORT_AR.md وPHASE8B_GUEST_CART_DIRECT_REPORT_AR.md. اكتمل G24 محليًا لسياسة قنوات البيع وشرط الكمية وأهليتها بتحديد صاحب المحل؛ راجع PHASE8B_WHOLESALE_POLICY_AR.md. اكتمل G13/G15 محليًا لعناوين الشحن والمتابعة وفق PHASE8B_SHIPPING_REPORT_AR.md. اكتمل G14 محليًا بخطوات الطلب والنجاح الأصلي وفق PHASE8B_CHECKOUT_STEPS_REPORT_AR.md؛ اكتملت محليًا الصور الخاصة/avatar والدعم والفيديو والإقلاع والهيدر/البحث والحملات والعروض ووجهات الإشعارات، وفق تقاريرها والقائمة الحية. اكتمل فحصBackend النهائي209/81604، وفحص المتجر603 ناجحًا وواحد HTTP حي مؤجل، والمراجعة المحلية والبناء Debug Android للنسختين من مصدر نظيف cef3630؛ تحقق الاسم والحزمة والإصدار والشعار وSHA256 وفق PHASE8_ANDROID_BUILD_REPORT_AR.md. في24 نوفمبر قرر المستخدم عمل الدومين والرفع بعد المحلي؛ التالي HTTPS وخادم تجريبي مستقل ثم rebuild للرابط الحقيقي وفحص الجهاز، ولا يعد التنفيذ المحلي إثبات تشغيل حي أو إذنًا باستعمال بيانات Doctor Bike. لا توقف تلقائي عند أول دفعة، ولا إعلان اكتمال8 أو اختبار جهاز لم يحدث. التصميم وسبلاش Doctor Bike محفوظان. الأعلام كلها مغلقة افتراضيًا؛ موافقة DB tests ما زالت RAM فقط، ولا MySQL/قاعدة محفوظة/SQL/بيانات Doctor Bike أو Push/نشر. خطة الإغلاق لا تختزل إلى فحص الهاتف، وiOS مؤجل صراحة.

نسخة Git المرجعية لهذه الوثيقة: `C:/laragon/www/retail-platform-backend/architecture/EXECUTION_HANDOFF_AR.md`. تقارير المراحل القديمة snapshots تاريخية؛ القرار الحالي يستبدل افتراض تطبيق العملاء الموحد دون تغيير نتائج الاختبارات التاريخية.

---

## 1. طريقة استخدام هذه الوثيقة

عند بدء شات تنفيذ جديد:

1. أرفق هذه الوثيقة أو أعطِ الشات مسارها.
2. اطلب تنفيذ **مرحلة واحدة فقط في كل مرة**.
3. يجب فحص الحالة الحالية قبل كل تعديل وعدم افتراض أن الملفات لم تتغير.
4. لا يتم استيراد ملف SQL، ولا تشغيل أي Migration على قاعدة Doctor Bike الحالية، ولا تعديل بياناتها أثناء تأسيس المنصة.
5. لا يتم Push أو نشر Production إلا بطلب صريح وبعد عرض نتائج الفحص والاختبارات.

نص الاستكمال الحالي موجود في القسم23؛ تعليمات المرحلة0 هناك مرجع للتأسيس فقط.

---

## 2. الهدف التجاري المعتمد

تحويل النظام الحالي إلى SaaS لإدارة عدة محلات، بحيث:

- يعمل الجميع على Backend واحد ودومين منصة واحد.
- يكون لكل محل قاعدة بيانات تشغيلية مستقلة.
- يوجد تطبيق إدارة Flutter موحّد لأصحاب المحلات والموظفين.
- يوجد مصدر Flutter واحد لمتاجر العملاء، يصدر تطبيقًا مستقلًا لكل محل، بهوية تثبيت وصفحة نشر وتحديثات تخصه.
- يكون لكل محل متجره ومنتجاته وطلباته وشعاره وألوانه وإعداداته المستقلة.
- يستطيع الشخص امتلاك أو إدارة أكثر من محل والتنقل بينها.
- يوجد Super Admin مركزي يستطيع إدارة المنصة والدخول المؤقت لأي محل للدعم مع تسجيل كامل للعملية.
- تبدأ المنصة بإدارة محلات التجزئة الحالية؛ المطاعم والقطاعات الأخرى ليست ضمن الإصدار الأول.

### ما ليس ضمن MVP

- نظام المطاعم والطاولات والمطبخ.
- تطبيق إدارة مختلف لكل محل؛ الإدارة تظل موحدة.
- دومين مستقل لكل محل؛ يمكن إضافته لاحقًا كميزة مدفوعة.
- تقارير مالية مجمعة بين عدة محلات في النسخة الأولى.
- Marketplace يجمع منتجات جميع المحلات في شاشة واحدة.
- إعادة كتابة النظام الحالي من الصفر.
- لوحة ويب تشغيلية بديلة بالكامل عن تطبيق الإدارة؛ لوحة الويب الأولى خاصة بإدارة المنصة.

---

## 3. الوضع الحالي المثبت بتاريخ الوثيقة

### مصادر الكود

| الجزء | المسار الحالي | الفرع | آخر Commit مفحوص | الحالة |
|---|---|---|---|---|
| Laravel Backend | `C:\laragon\www\doctor-bike` | `main` | `aa196f5` | نظيف وقت الفحص |
| Flutter Admin | `C:\flutter_projects\doctorbike` | `main` | `e2557fa7` | نظيف وقت الفحص |
| Flutter Customer Store | `C:\flutter_projects\doctorbike_store` | `master` | `bca71c6` | يوجد `android/build/` غير متتبع ويُعامل كملف Build لا كمصدر |

### قاعدة البيانات المرجعية

- المسار: `C:\Users\Hazem\Downloads\u227071417_dr_bike (10).sql`
- تاريخ التصدير داخل الملف: 18 نوفمبر 2026، الساعة 17:01 UTC.
- الحجم: نحو 119 MB.
- MariaDB 11.8.9.
- عدد الجداول في التصدير: **289 جدولًا**.
- عدد ملفات Laravel migrations الحالية: **438 ملفًا**.
- عدد جداول `online_store_*`: **25 جدولًا**.
- لا توجد أعمدة عامة من نوع `tenant_id` أو `store_id` أو `organization_id` تفصل بيانات المحلات داخل الجداول التشغيلية.
- الملف يحتوي بيانات فعلية وحساسة مثل بيانات مستخدمين وPassword hashes وTokens، لذلك يمنع وضعه في Git أو مشاركته خارج قناة آمنة.

### حقائق تقنية مهمة

- Backend الحالي: Laravel 13، PHP 8.3، Sanctum 4.
- `QUEUE_CONNECTION=sync` في المثال الحالي؛ لا يصلح كأساس نهائي لمهام Provisioning وتشغيل جميع المحلات.
- `CACHE_DRIVER=file` و`FILESYSTEM_DISK=local` في المثال الحالي.
- تطبيق الإدارة يثبت عنوان API حاليًا على `https://dr-bike.shop/api/`.
- تطبيق المتجر يستخدم `STORE_API_BASE_URL` وقت البناء، لكنه يعود افتراضيًا إلى `https://dr-bike.shop`؛ لا يملك حاليًا Store Context ديناميكيًا كاملًا وقت التشغيل.
- تطبيق الإدارة يحتوي تقريبًا على 1,077 استخدامًا مباشرًا للون الأساسي و343 استخدامًا للون الثانوي؛ الثيم الديناميكي يحتاج Refactor تدريجيًا.
- تطبيق المتجر يستخدم Theme في أجزاء جيدة، لكنه ما زال يحتوي عددًا كبيرًا من الألوان المباشرة؛ يجب مراجعته للـBranding الديناميكي.
- Laravel يحتوي 24 Scheduler entry و48 Console command و8 Jobs وقت الفحص.
- 56 ملف PHP على الأقل يتعامل مباشرة مع Storage أو paths أو رفع الملفات.
- 12 ملف PHP على الأقل يستخدم Cache بصورة مباشرة.
- توجد 39 Route تجريبية تبدأ بـ`/test`، وبعض المسارات الحساسة تستخدم قيمة احتياطية ثابتة لتوكن تشغيل؛ هذه مشكلة إطلاق يجب إغلاقها.
- توجد مسارات API عامة تنشئ Admin مثل `/register` و`/quick/register`، بالإضافة إلى `Auth::routes()` للويب.
- تسجيل عميل المتجر العام في `routes/api_store.php` مختلف عن إنشاء Admin ويجب أن يبقى متاحًا ضمن سياق المتجر الصحيح.

هذه الأرقام Snapshot وليست بديلًا عن إعادة الفحص عند بدء التنفيذ.

---

## 4. قرار تقسيم Repositories

التحويل كبير بما يكفي لاعتباره منتجًا جديدًا. المطلوب إنشاء **ثلاثة Repositories جديدة** مع الحفاظ على Git history:

1. `retail-platform-backend`
   - Fork/clone من Laravel الحالي.
   - يحتوي Platform Web Admin وPlatform API وTenant runtime والـBusiness APIs والـStore APIs.

2. `retail-platform-admin-app`
   - Fork/clone من تطبيق الإدارة الحالي.
   - APK موحّد لأصحاب المحلات والموظفين.

3. `retail-platform-store-app`
   - Fork/clone من تطبيق متجر Doctor Bike الحالي.
   - مصدر مشترك ينتج تطبيق متجر مستقلًا لكل محل بإعدادات بناء موثقة؛ لا شاشة اختيار محلات للزبون ولا repository جديد لكل محل.

الأسماء مؤقتة حتى اختيار اسم المنتج. لا يُنشأ Remote ولا يتم Push قبل اعتماد الاسم وحساب GitHub المقصود.

### قواعد فصل المشاريع

- تبقى Repositories الحالية صيانةً لنظام Doctor Bike العامل حتى اكتمال Pilot.
- لا يتم نسخ `.env` أو `vendor` أو `node_modules` أو `build` أو SQL dumps أو uploads إلى المشروع الجديد.
- يُحفظ تاريخ Git بدل نسخ الملفات يدويًا، لتسهيل تتبع الأصل ونقل الإصلاحات الضرورية.
- أي إصلاح Production عاجل أثناء فترة التطوير يُنفذ في Legacy أولًا، ثم يُنقل إلى المنصة بCommit واضح عند الحاجة.
- بعد نجاح نقل Doctor Bike للمنصة تصبح المنصة هي المصدر الرئيسي ويمكن أرشفة Legacy لاحقًا.

---

## 5. الشكل النهائي للنظام

```text
                     Platform Web Admin
                            |
Flutter Admin App ---- Platform API / Central Auth
                            |
                     Central Platform DB
                            |
                 Tenant Resolver + Tenant Context
                    /          |          \
             Store A DB    Store B DB    Store C DB
                 |              |             |
          Store A files   Store B files  Store C files

Shared Flutter Store Source + Shop Build Profiles
                    /          |          \
             Store A App   Store B App   Store C App
                    \          |          /
                Shared Store API / validated store context
```

### قاعدة البيانات المركزية

تحتوي فقط بيانات المنصة والهوية والاشتراكات والربط، وليس فواتير أو مخزون المحلات.

### قاعدة بيانات كل محل

تحتوي نسخة من Schema التشغيلية الحالية: المنتجات، المبيعات، المخزون، الموظفين، الزبائن، الصيانة، الحسابات، وبيانات المتجر الإلكتروني.

هذا الاختيار مناسب لأن النظام الحالي كبير جدًا ويحتوي 289 جدولًا بلا Tenant columns. إضافة `tenant_id` لكل الجداول والعلاقات والQueries أخطر وأطول من عزل قاعدة لكل محل.

---

## 6. نموذج البيانات المركزي المقترح

لا تستخدم Cross-database foreign keys. استخدم UUIDs عامة، واحتفظ بالمفاتيح المحلية داخل قاعدة المحل.

### الهوية والملكية

- `platform_users`: الهوية المركزية، البريد/الهاتف، كلمة المرور، حالة الحساب، وMFA مستقبلًا.
- `organizations`: المالك التجاري الأعلى؛ يمكن أن يملك عدة محلات.
- `organization_memberships`: علاقة المستخدم بالمؤسسة: owner أو manager أو billing.
- `stores`: UUID، المؤسسة، الاسم، slug، نوع النشاط، timezone، العملة، الحالة ومرجع قاعدة المحل.
- `store_memberships`: المستخدم المركزي، المحل، الدور، الحالة، و`tenant_user_id` المقابل لـ`users.id` داخل قاعدة المحل.
- `store_invitations`: دعوات مشفرة ومحدودة الصلاحية لإنشاء الموظفين والمديرين.

### الهوية البصرية والوصول

- `store_brandings`: الاسم الظاهر، logos، primary/secondary colors، invoice logo وbranding version. أصول اسم التطبيق والأيقونة والسبلاش المثبتة تتبع ملف بناء المتجر؛ Doctor Bike يحتفظ بأصوله الأصلية. تطبيق الإدارة يحافظ على السبلاش الأصلي.
- `store_domains`: slug ومسارات المنصة، مع إمكانية custom domain لاحقًا.
- `platform_personal_access_tokens`: Tokens مركزية تحتوي metadata للسياق المختار.
- `support_access_sessions`: سبب ومدة ونطاق دخول Super Admin للمحل وread-only status.
- `platform_audit_logs`: كل العمليات الحساسة على مستوى المنصة والدخول للمحلات.

### الاشتراكات والتشغيل

- `plans`
- `plan_features`
- `subscriptions`
- `subscription_events`
- `tenant_provisioning_runs`
- `tenant_migration_runs`
- `tenant_backup_runs`
- `tenant_schema_versions`
- سجل طلبات تطبيقات المتجر وإصداراتها، مقترح للمرحلة8: store UUID، هوية البناء، Android applicationId، iOS bundleId، نسخة المصدر/الإعدادات، حالة الطلب والبناء والمراجعة والنشر وروابط صفحات المتاجر. هذا ليس جدولًا منفذًا بعد، ولا يخزن مفاتيح التوقيع الخام.

### الأجهزة والتكاملات

- `platform_devices`
- `store_device_subscriptions`
- `integration_connections`: إعدادات مشفرة لكل محل، بدون أسرار في Flutter.
- `integration_routes`: ربط webhook identifiers مثل WhatsApp phone number أو Meta page أو fingerprint device بالمحل الصحيح.

### داخل قاعدة المحل

- تبقى جداول العمل الحالية كما هي قدر الإمكان.
- يبقى `users` هو المستخدم المحلي الذي تشير له العلاقات الحالية مثل `created_by` و`updated_by`.
- المستخدم المركزي الواحد قد يرتبط بـ`users.id` مختلف في كل محل.
- عملاء المتجر الإلكتروني يبقون Tenant-local في الإصدار الأول؛ لا حاجة لتحويلهم إلى Platform users.
- جداول `online_store_*` تصبح مستقلة تلقائيًا لأن كل محل يملك قاعدة منفصلة.

---

## 7. مسارات النظام المقترحة

### Platform Web

- `/platform/login`
- `/platform/dashboard`
- `/platform/organizations`
- `/platform/stores`
- `/platform/subscriptions`
- `/platform/provisioning`
- `/platform/backups`
- `/platform/support-access`
- `/platform/audit-logs`

### Platform API

- `POST /api/platform/auth/login`
- `POST /api/platform/auth/logout`
- `GET /api/platform/me`
- `GET /api/platform/stores`
- `POST /api/platform/stores/{store}/switch`
- `GET /api/platform/stores/{store}/bootstrap`
- `GET /api/platform/store-resolve/{slug}`
- `POST /api/platform/support-access`
- `DELETE /api/platform/support-access/{session}`

### Tenant Admin API

تبقى غالبية مسارات `/api/*` الحالية لتقليل تغييرات Flutter، لكن لا تعمل إلا بعد:

1. مصادقة Platform token.
2. التحقق من Store membership أو Support session.
3. التحقق من الاشتراك.
4. إنشاء Tenant context.
5. تبديل DB connection.
6. تحميل المستخدم المحلي وربطه بالطلب.

### Store Customer API

- التطبيق المستقل يحدد محله من build profile موثوق الإعداد ويربط bootstrap بهوية المحل المحددة؛ slug داخل الرابط يستخدم للتحقق والتوجيه فقط، ولا يبدل متجر التطبيق.
- يمكن الحفاظ على مسارات `api_store.php` الحالية خلف Compatibility layer.
- المسارات العامة للقراءة تسمح بالـslug.
- أي Login أو Cart أو Checkout أو Favorite يجب أن يستخدم Store-scoped customer session.
- لا يجوز الاعتماد على `X-Store-ID` وحده للوصول الإداري؛ أي Store id مرسل من العميل يُتحقق منه مقابل التوكن والعضوية.
- اسم الحزمة وStore UUID المضمنان في التطبيق ليسا أسرارًا ولا إثبات صلاحية. الباكند يتحقق من نطاق جلسة العميل وملكية كل مورد وحالة المحل، ويرفض تعارض token/path/header/body. أي محاولة تعديل التطبيق لا تتجاوز حدود البيانات الخاصة.

### الروابط العامة

- `https://platform-domain.com/s/{store-slug}`
- `https://platform-domain.com/s/{store-slug}/products/{listing_id}?store_id={store_uuid}`
- الروابط العميقة الموثقة تفتح تطبيق المحل المعني والمنتج الصحيح. رابط محلB داخل تطبيقA لا يغير سياقه؛ يوجه خارجيًا لتطبيقB/صفحته عند توافرها أو يظهر عدم توافق. تضبط App Links وUniversal Links لكل تطبيق بحيث لا تتنافس النسخ على جميع روابط المحلات.

يجب اختيار اسم منتج ودومين عام؛ `dr-bike.shop` مناسب لـDoctor Bike نفسه وليس كهوية عامة لجميع أنواع المحلات.

---

## 8. تدفق تسجيل الدخول وتبديل المحل

### صاحب المحل والموظف

1. يسجل الدخول مرة واحدة بحساب Platform.
2. يعيد السيرفر قائمة المحلات المصرح بها.
3. إن كان لديه محل واحد يتم اختياره تلقائيًا.
4. إن كان لديه أكثر من محل تظهر شاشة اختيار المحل.
5. اختيار المحل يصدر Token/Session محددة بذلك المحل.
6. Middleware يحمّل `tenant_user_id` المقابل ويجعل الكود الحالي يرى المستخدم المحلي.
7. عند التبديل: إلغاء الطلبات الجارية، تنظيف GetX/controllers/cache المحلي، تحميل Branding وصلاحيات المحل الجديد، ثم إصدار سياق جديد.

### Super Admin

- لا يُنشأ له مستخدم دائم داخل كل محل.
- ينشئ Support access session بسبب واضح ومدة محددة.
- الوضع الافتراضي Read-only، وتُطلب صلاحية إضافية للتعديل.
- يظهر Banner دائم داخل التطبيق/الويب يوضح أن الجلسة جلسة دعم.
- تسجل كل عملية مع Platform admin وStore id وSupport session id.
- تنتهي الجلسة تلقائيًا ولا تشترك في إشعارات المحل الدائمة.

### عملاء المتجر

- يثبت العميل تطبيق المحل مباشرة من صفحة نشره؛ لا قائمة محلات أو بحث عن محلات داخل تطبيق العملاء.
- التطبيق يحمل هوية محلية تخص المحل قبل الشبكة، ثم يجلب Store bootstrap ويتحقق من UUID والبيئة المحددين في build profile: الاسم، الشعار، الألوان، حالة المتجر وAPI context.
- Browsing العام يمكن أن يكون بدون حساب حسب إعداد المحل.
- Login والطلبات والمفضلة تبقى خاصة بذلك المحل.

---

## 9. الهوية البصرية

### قيم Branding الأساسية

- الاسم التجاري.
- الشعار الفاتح والداكن والصغير.
- اللون الأساسي والثانوي وألوان الحالة المسموح تخصيصها.
- أصول Splash لتطبيق المتجر ضمن بناء المحل؛ تبقى أصول Doctor Bike الأصلية كما هي، وكذلك سبلاش تطبيق الإدارة.
- شعار الفواتير والتقارير.
- بيانات التواصل وروابط الشبكات.
- Store icon داخل التطبيق.

تطبيق الإدارة يحتفظ باسمه وأيقونته وسبلاشه الموحدين. تطبيق متجر العملاء مستقل لكل محل: اسم مثبت وLauncher icon وAndroid applicationId وiOS bundleId وأصول launch/splash وإعدادات روابط وإشعارات خاصة به. تنفذ هوية التثبيت وقت البناء؛ تحميل Branding من API لا يغير معرّف الحزمة أو أيقونتها أو هوية التوقيع. تغيير أصول البناء لاحقًا يتطلب إصدارًا جديدًا.

### التنفيذ في Flutter

- إنشاء `StoreContext` و`StoreBrandingService` مركزيين.
- بناء `ThemeData` و`ColorScheme` وTheme extensions من Branding المستلم.
- تخزين آخر Branding ناجح لكل Store مع version وfallback عام.
- عدم تمرير الألوان يدويًا بين الشاشات.
- استبدال `AppColors.primaryColor` و`secondaryColor` تدريجيًا بالـsemantic theme tokens.
- التحقق من contrast وعدم قبول لون يجعل النص غير مقروء.
- إعادة بناء واجهة الإدارة عند تبديل المحل بعد تنظيف حالته. تطبيق المتجر مثبت على محل واحد؛ يعاد تحميل Branding لنفس UUID فقط، مع أصول محلية سليمة للإقلاع الأول Offline، ولا توجد شاشة تبديل محلات للعملاء.

### التنفيذ في Backend

- Branding موجود مركزيًا؛ يستعمله اختيار المحل في الإدارة وbootstrap المتجر المستقل قبل فتح Tenant DB.
- ملفات Branding تحفظ بمسار يحتوي Store UUID.
- كل تعديل Branding يسجل audit ويزيد branding version لإبطال الكاش.

---

## 10. المتجر الإلكتروني لكل محل

الوضع الحالي يحتوي تطبيق متجر مستقل و25 جدولًا باسم `online_store_*`، لذلك لا يجوز اعتباره مجرد صفحة ويب.

### المطلوب

- متجر منفصل منطقيًا لكل محل، مع Catalog وListings وCategories وBanners وPromotions وCoupons وReviews وFavorites وSupport وإعدادات خاصة.
- `online_store_settings` يبقى سجل إعدادات داخل قاعدة المحل.
- الطلبات الناتجة تدخل قاعدة المحل نفسها وتظهر في تطبيق الإدارة لذلك المحل.
- يمكن تفعيل أو تعطيل المتجر وCheckout وCOD لكل محل.
- كل Store URL وDeep link يحمل slug المحل.
- كود المتجر مشترك، لكن كل محل يستلم تطبيقًا مستقلًا؛ Branding الديناميكي داخل التطبيق لا يغير المحل المحدد في بنائه.
- حسابات العملاء وcarts وsessions وfavorites تخص قاعدة المحل، ولا يوجد حفظ محلات أو تبديل بينها في تطبيق العملاء ضمن النطاق الحالي.
- مشاركة المنتج يجب أن تشمل Store slug وProduct id؛ رقم المنتج وحده غير كافٍ لأن الأرقام تتكرر بين القواعد.

### Compatibility

- نسخة Doctor Bike فقط يمكنها معالجة روابطه القديمة وفق mapping صريح، مع الحفاظ على هويته وأصوله. لا fallback إلى Doctor Bike في تطبيقات المحلات الأخرى أو عند نقص الإعدادات.
- Store UUID والبيئة إلزاميان في إعدادات كل نسخة؛ الإعداد الناقص أو bootstrap المتعارض يمنع الدخول بدل فتح محل آخر.
- Full web storefront يمكن إضافته بعد استقرار الـAPI؛ في MVP يوجد Platform web admin وروابط منتجات عامة وتطبيق متجر العملاء.

---

## 11. Tenant Context في Laravel

إنشاء مكونات واضحة بدل توزيع منطق تغيير الاتصال داخل Controllers:

- `TenantContext`
- `TenantConnectionManager`
- `StoreResolver`
- `ResolveTenant` middleware
- `RequireStoreMembership` middleware
- `RequireActiveSubscription` middleware
- `BindTenantUser` middleware
- `ClearTenantContext` middleware/finalizer
- `TenantAwareJob` contract/trait
- `TenantAwareCommand` helper

### قواعد إلزامية

- لا يتم اختيار قاعدة من اسم يرسله المستخدم مباشرة.
- قاعدة المحل تُستخرج من سجل مركزي موثوق.
- اسم قاعدة البيانات يُولد من UUID/identifier آمن وليس من slug خام.
- يتم مسح الاتصال وContext بعد كل request/job، خصوصًا مع Reverb أو long-running workers.
- كل Log يحتوي `store_uuid` و`organization_uuid` وrequest id.
- أي Queue job يخزن Store UUID صراحة ويعيد تهيئة Context عند التنفيذ.
- أي Cache key أو Lock يحتوي Store UUID.
- أي Rate limiter إداري يحتوي Store UUID إضافة للمستخدم/IP.

---

## 12. الملفات والكاش والطوابير والمهام المجدولة

### الملفات

- Prefix موحد: `tenants/{store_uuid}/...`.
- منع استخدام paths عامة قد تصطدم بين محلين.
- الصور والفواتير والمرفقات والتصدير والنسخ المؤقتة كلها Tenant-scoped.
- الروابط العامة تستخدم signed URLs أو mapping آمن، ولا تكشف مسار قاعدة البيانات.

### الكاش

- مثال: `tenant:{store_uuid}:app_setting:{key}` بدل `app_setting:{key}`.
- نفس القاعدة تطبق على WhatsApp، الحضور، التذكيرات، الأهداف، المحادثات والLocks.
- تبديل المحل في Flutter يمسح أي cache غير موسوم بـStore UUID.

### Queue

- نقل Production من `sync` إلى Redis أو Database queue حسب البنية المتاحة.
- Provisioning والنسخ الاحتياطية والإشعارات والمزامنة لا تنفذ داخل HTTP request.
- Retry وidempotency وfailed jobs monitoring إلزامية.

### Scheduler

- الـ24 Scheduler entry الحالية تعمل اليوم على اتصال واحد.
- إنشاء Central dispatcher يختار المحلات النشطة، ثم يرسل Job محددة لكل محل.
- استخدام distributed locks بمفتاح المحل.
- لا تشغّل job لمحل موقوف أو أثناء restore إلا حسب سياسة واضحة.
- تسجيل بداية ونهاية وفشل كل تشغيل مع Store UUID.

### النسخ الاحتياطية

- Backup منفصل لكل قاعدة محل وملفاته.
- Central DB لها Backup مستقل.
- retention وchecksum وencryption وسجل نجاح/فشل.
- اختبار Restore دوري على بيئة معزولة؛ وجود ملف backup وحده ليس إثباتًا لصلاحيته.

---

## 13. التكاملات والـWebhooks

كل تكامل يجب أن يعرف المحل قبل فتح Tenant DB:

- WhatsApp: الربط بواسطة `phone_number_id` أو business account identifier.
- Meta/Instagram: الربط بواسطة Page/Instagram account/recipient id.
- Shiply: مفتاح أو مسار webhook سري خاص بالمحل.
- Fingerprint: ربط serial/device id بالمحل.
- Tuya/Smart Home: credentials وإعدادات خاصة بكل محل.
- Firebase: تسجل هوية Android/iOS لكل نسخة وتربط بإعداداتها الصحيحة، سواء اختير مشروع مشترك أو مشاريع مستقلة لاحقًا. Device registrations وtopics وnotification targets تربط بالمحل وهوية التطبيق والبيئة؛ لا يستقبل تطبيقA إشعارB.

الأسرار تحفظ مشفرة في Backend، ولا تُعاد كاملة إلى Flutter، ولا توضع في Central logs أو Git.

---

## 14. Provisioning محل جديد

يجب أن تكون العملية Job قابلة لإعادة المحاولة Idempotent:

1. إنشاء `store` بحالة `provisioning`.
2. إنشاء identifier وDatabase name آمنين.
3. إنشاء قاعدة المحل أو تخصيصها.
4. تشغيل Tenant schema/migrations في القاعدة الجديدة فقط.
5. تشغيل `TenantBaselineSeeder` للبيانات الافتراضية والصلاحيات والإعدادات.
6. إنشاء المستخدم المحلي الأول وربطه بعضوية المالك المركزية.
7. إنشاء storage namespace.
8. حفظ Branding الافتراضي.
9. تشغيل smoke checks: DB، Login، Settings، Products endpoint وStore bootstrap.
10. تحويل الحالة إلى `active` عند النجاح.
11. عند الفشل: تسجيل الخطوة والخطأ، ومنع التفعيل، وعدم حذف أي مورد تلقائيًا بدون سياسة آمنة.

### طلب تطبيق متجر مستقل — مسار منفصل عن تجهيز قاعدة المحل

مالك محل مخول يطلب التطبيق ويدخل الاسم واللغات والشعار والأيقونة والألوان وبيانات التواصل وروابط الدعم والخصوصية وبيانات وصف المتجر. تراجع المنصة الطلب، وتربطه بـStore UUID وملف بناء مستقل. يدعم السجل طلب تصحيح البيانات وإعادة البناء، مع حالات draft/submitted/needs_changes/approved/building/build_failed/ready_for_review/submitted_to_store/published/rejected، وآخر خطأ ومحاولة وإصدار.

فشل بناء تطبيق أو رفض المتجر لا يعطل قاعدة المحل أو تطبيق الإدارة. أول Pilot يبني محليًا وينشر بخطوة تشغيلية منفصلة؛ الرفع الآلي ليس شرطًا لتجهيز النسخ المحلية. مفاتيح التوقيع وكلمات مرورها وبيانات خدمات النشر تحفظ خارج Git وخارج ملفات إعداد العميل العامة، مع ربط مرجعي وحفظ آمن لاستمرار تحديث نفس التطبيق. تفاصيل التنفيذ في `C:/flutter_projects/retail-platform-store-app/docs/STORE_APP_RELEASE_PLAN_AR.md`.

### Baseline schema

- لا تستخدم نسخة SQL الإنتاجية Template للمحلات الجديدة.
- المصدر الحقيقي هو migrations + seeders بعد إثبات أن fresh install يعمل في قاعدة Disposable منفصلة.
- بسبب وجود 438 migration، يمكن لاحقًا إنشاء Schema snapshot لتسريع Provisioning، مع بقاء migrations بعد snapshot قابلة للتطبيق.
- يجب مقارنة نتيجة fresh schema مع الـ289 جدولًا الفعلية وتوثيق الاختلافات المقصودة.

---

## 15. نقل Doctor Bike ليصبح أول محل

1. إنشاء Central DB والمنصة بدون لمس قاعدة Doctor Bike.
2. إنشاء Organization وStore لـDoctor Bike.
3. تسجيل قاعدة Doctor Bike الحالية كTenant موجود بدل نسخ البيانات في البداية.
4. إنشاء Platform users للمالكين والمديرين والموظفين المطلوبين.
5. إنشاء `store_memberships` وربط كل حساب بـ`tenant_user_id` الصحيح.
6. الحفاظ على العملاء العاديين داخل قاعدة Doctor Bike.
7. نقل/ربط Branding الحالي.
8. تشغيل المنصة في وضع Compatibility خلف Feature flag.
9. اختبار تطابق التقارير والمبيعات والمخزون والطلبات والمتجر قبل وبعد التبديل.
10. إلغاء Tokens الإدارية القديمة عند Cutover وإجبار تسجيل دخول واحد جديد إذا لزم.
11. إبقاء Rollback يسمح بالعودة لتوجيه Doctor Bike إلى المسار القديم خلال نافذة الإطلاق.

لا يتم تغيير IDs أو إعادة كتابة العلاقات المالية أثناء النقل.

---

## 16. الأمن قبل البيع

هذه مرحلة مانعة للإطلاق وليست تحسينًا اختياريًا:

- إغلاق `/register` و`/quick/register` لإنشاء Admin؛ الإنشاء يتم عبر Provisioning/Invitation فقط.
- فصل تسجيل عميل المتجر عن تسجيل موظف أو Admin.
- إزالة أو حماية Routes `/test/*` وعددها 39 وقت الفحص.
- حذف أي default fallback token لمسارات التشغيل الحساسة.
- تعطيل Web registration غير المطلوب من `Auth::routes()`.
- منع IDOR عبر اختبار كل resource تحت Tenant context.
- استخدام authorization policies والPermissions الحالية بعد ربط المستخدم المحلي.
- Rate limiting مركزي وTenant-aware.
- تشفير integration secrets وDB credentials.
- Audit للدخول، تبديل المحل، تعديل الاشتراك، الدعم، Provisioning، backups وعمليات Super Admin.
- Session expiration وtoken revocation عند حذف العضوية أو إيقاف المحل.
- مراجعة SQL dump والنسخ الاحتياطية كأسرار وعدم وضعها في Git.
- إضافة Security headers، CSRF للويب، signed webhook verification، وتوحيد error responses.

---

## 17. مراحل التنفيذ

### المرحلة 0 — تأسيس المنتج وعزل الكود

**الناتج:** ثلاث نسخ عمل جديدة محفوظة التاريخ، دون تغيير Legacy.

- اعتماد اسم المنتج والدومين العام وأسماء Repositories.
- توثيق SHAs الحالية وحالة كل repo.
- إنشاء clones محلية جديدة مع Git history.
- إعداد `.env.example` آمن دون أسرار.
- إضافة Architecture Decision Records للقرارات الأساسية.
- إعداد CI أولي: PHP lint/Pint/tests غير المعتمدة على بيانات Production، Flutter analyze/test.
- إضافة SQL وbackups وuploads وbuild outputs إلى ignore rules.

**بوابة القبول:** Legacy status لم يتغير، repos الجديدة تبني/تحلل بنفس مستوى الأصل، ولا توجد أسرار في Git.

### المرحلة 1 — إغلاق المخاطر وبناء Baseline قابل للتثبيت

- معالجة مسارات التسجيل الإداري العامة.
- إزالة/حماية test and deploy routes.
- جرد migration failures على قاعدة Disposable فقط.
- إنشاء `TenantBaselineSeeder`.
- إنشاء schema comparison report.
- إضافة Feature flag للـPlatform mode والـLegacy mode.

**بوابة القبول:** تثبيت محل فارغ من المصدر دون dump، ونجاح smoke tests الأساسية.

### المرحلة 2 — Central Platform DB وWeb Admin

- إنشاء connection ومigrations المركزية.
- Models/Policies/Audit.
- Platform authentication.
- Web dashboard للمؤسسات والمحلات والخطط والاشتراكات.
- CRUD أولي للمحلات بحالة draft دون Provisioning آلي بعد.

**بوابة القبول:** Super Admin يدير Organization وStore وSubscription دون فتح Tenant DB.

### المرحلة 3 — Tenant runtime

- TenantContext وConnectionManager وMiddleware.
- Store-scoped tokens.
- Bind local user.
- Tenant-aware logs/cache/rate limits.
- اختبارات عزل تستخدم محلين لهما IDs متطابقة.

**بوابة القبول:** لا يستطيع Token للمحل A قراءة أو تعديل أي بيانات في B حتى مع تغيير IDs أو headers.

### المرحلة 4 — Provisioning وMigrations وBackups

- Job إنشاء المحل.
- Migration runner لكل Tenant.
- Seeder وstorage namespace.
- Backup/restore registry.
- retry/idempotency/rollback states.

**بوابة القبول:** إنشاء محل جديد كامل آليًا، فشل قابل للاستكمال، وRestore مثبت على بيئة معزولة.

### المرحلة 5 — Multi-store identity وSuper Admin support

- Platform users/organizations/memberships.
- Invite flow.
- Store selection/switch endpoints.
- Support access sessions والـaudit banner.
- subscription enforcement.

**بوابة القبول:** مالك واحد يدير محلين بدور مختلف، وموظف لا يرى غير محله، ودخول الدعم ينتهي ويُسجل.

### المرحلة 6 — تطبيق الإدارة

- استبدال Base URL الثابت بـPlatform environment configuration.
- Central login وقائمة المحلات.
- Store switch وإعادة تهيئة GetX/state/cache.
- Store-scoped token refresh/logout.
- معالجة suspended subscription وprovisioning states.
- إبقاء الشاشات التشغيلية الحالية متوافقة.

**بوابة القبول:** APK واحد يدخل حسابًا يملك محلين ويتنقل بينهما دون تسرب شاشة أو cache أو طلب شبكة.

### المرحلة 7 — Branding الديناميكي

- StoreBranding API/cache/version.
- Dynamic Theme في Admin app.
- Dynamic Theme في Store app.
- logos/invoice branding؛ السبلاش الأصلي ثابت في تطبيق الإدارة وDoctor Bike. أصول سبلاش المتاجر الجديدة جزء من بناء كل نسخة في المرحلة8.
- refactor تدريجي للاستخدامات المباشرة للألوان.
- contrast and fallback tests.

**بوابة القبول:** محل A وB يظهران بهويتين مختلفتين من نفس APK، بما في ذلك بعد offline restart باستخدام آخر Branding معروف.

هذه بوابة فحص المرحلة7 التاريخية وليست نموذج توزيع تطبيق العملاء المعتمد بعد القرار الجديد. نحافظ على خدمة الهوية والكاش والثيم؛ بوابة المرحلة8 التالية تتطلب تطبيقين مستقلين. تطبيق الإدارة يظل APK واحدًا متعدد المحلات.

### المرحلة 8 — تطبيق متجر مستقل لكل محل من كود مشترك

#### 8أ — البناء والهوية أولًا

- إعداد build profile لكل محل، مرتبط بـStore UUID وبيئة محددة: الاسم وapplicationId وbundleId والأيقونة وأصول السبلاش والهوية المحلية وتهيئة الروابط والإشعارات. لا مفاتيح خاصة في الملف العام.
- إعداد flavors أو توليد إعدادات البناء من مصدر مضبوط؛ لا نسخ كود يدوي أو تعديل ملفات عميل فوق ملفات عميل آخر داخل checkout نفسه.
- سكربت بناء يتحقق من الإعدادات والأصول وتوافق هوية التطبيق، ويخرج artifact ومعلومات store/profile/source commit/version/hash؛ signing inputs منفصلة وآمنة.
- تحديد حساب النشر وهوية التوقيع لكل تطبيق وسجل إصداراته؛ لا تغيير package/bundle ID بعد إطلاقه لتسليم تحديث عادي.
- مخطط طلب التطبيق ومراجعته وتسجيل المحاولات حسب القسم14، ثم واجهات الطلب والمعالجة ضمن نطاق المرحلة8؛ لا افتراض رفع آلي عند اعتماد الطلب.
- تجربة نسختين Debug اصطناعيتين مع معرفين جديدين يمكن تثبيتهما معًا، دون استبدال أي Doctor Bike أصلي أو نشر فعلي.

**بوابة8أ:** تثبيت التطبيقين جنبًا إلى جنب على Android، لكل منهما اسم وأيقونة وهوية إقلاع محلية ومحل ثابت. لا تنفتح شاشة اختيار محلات. Doctor Bike الأصلي وسبلاشه محفوظان. تجهيز iOS والتحقق منه يوثقان منفصلين؛ نجاح Android لا يثبت بناء iOS.

#### 8ب — تدفق العملاء وعزل البيانات

- Bootstrap قبل Home، يتحقق من المحل والبيئة في ملف البناء؛ رفض نقص الإعدادات أو اختلاف UUID، دون fallback إلى محل آخر.
- Store-scoped customer auth/cart/favorites/orders/support وربط المنتجات والأقسام والإعدادات بنفس قاعدة المحل.
- روابط منتجات تحمل slug، وApp Links/Universal Links مخصصة للتطبيق الصحيح؛ رابط محل مختلف لا يبدل سياق النسخة.
- فصل local storage والكاش والجلسات حسب البيئة والمحل، بالإضافة لعزل نظام التشغيل بين التطبيقين.
- Compatibility mode وروابط Doctor Bike القديمة في نسخته فقط، مع بقاء التصميم والسبلاش الأصليين.

**بوابة8ب:** تطبيقA وتطبيقB المثبتان معًا يعرضان بيانات محليهما فقط، حتى مع IDs محلية متطابقة، أو تبديل حساب أو token أو path/header/body أو رابط محل آخر. لا تختلط السلة أو المفضلة أو الطلبات. الإيقاف والخروج وOffline لا يفتحون بيانات محل بديل.

### المرحلة 9 — Tenant-aware operations والتكاملات

- Scheduler dispatcher للـ24 jobs الحالية.
- Queue workers وmonitoring.
- tenant-prefixed file paths and cache keys.
- WhatsApp/Meta/Shiply/Fingerprint/Tuya routing.
- FCM device registry وإشعارات معزولة بالمحل وهوية التطبيق والبيئة، مع بقاء الإدارة الموحدة متعددة المحلات.
- per-tenant backup and retention.

**بوابة القبول:** webhook/job/notification يصل لمحل واحد صحيح، ولا يوجد fallback إلى default DB.

### المرحلة 10 — Migration وPilot والإطلاق

- إنشاء Demo tenant.
- نقل Doctor Bike كأول Tenant.
- إضافة محل خارجي Pilot.
- مراجعة وإطلاق تطبيق متجر مستقل لكل محل Pilot، مع صفحة نشر وبيانات خصوصية ودعم وحسابات وتوقيع وإصدارات تخصه. الرفع والنشر يحتاجان طلبًا صريحًا؛ تجهيز ملف البناء لا يعني الموافقة على النشر.
- UAT للمحاسبة والمخزون والمتجر والصلاحيات.
- load/security/backup restore tests.
- إطلاق تدريجي ومراقبة ثم توسيع العملاء.

**بوابة القبول:** نجاح Pilot فعلي وRollback مجرّب قبل بيع المنصة على نطاق أوسع.

---

## 18. الاختبارات الإلزامية

### عزل البيانات

- Store A وB لديهما Product id=1 وUser id=1؛ كل طلب يعيد بيانات محله فقط.
- تغيير path/header/body لا يسمح بالوصول لمحل آخر.
- cache وfiles وrate limits لا تتصادم عند تكرار IDs.

### الحسابات والصلاحيات

- نفس Platform user يملك محلين ويكون Employee في ثالث.
- حذف العضوية يلغي Store token مباشرة.
- Admin المحلي لا يصبح Platform Super Admin.
- Support access لا يعمل بعد انتهاء مدته ويسجل كل تعديل.

### المتجر

- Home/catalog/checkout يستخدم Store context الصحيح.
- Product link يحمل Store slug.
- Cart/favorites/customer sessions معزولة.
- تعطيل checkout أو store في محل لا يؤثر على غيره.
- تطبيقان مستقلان يعملان معًا، ولا يستطيع رابط أو جلسة عميل تحويل نسخةA إلى متجرB. قيد Flutter لا يغني عن تحقق الباكند من الجلسة وملكية المورد.
- ملفات البناء ترفض خلط UUID والبيئة وpackage/bundle IDs والأصول وإعدادات Firebase؛ أول إقلاع Offline يظهر هوية المحل المحلية فقط.
- تحديث نسخةA يثبت فوقA ويحافظ على بياناته المسموح بها، دون تغييرB. بيانات التوقيع وartifacts لا تدخل Git.

### العمليات الخلفية

- كل Scheduler task ينفذ مرة لكل Tenant نشط.
- Job مع Store UUID غير صالح يفشل بأمان ولا يستخدم default DB.
- Webhook مجهول لا يفتح أي Tenant DB.
- Backup وrestore مثبتان لكل محل.

### النقل

- مقارنة عدد السجلات والتقارير المالية والمخزون قبل وبعد Cutover.
- عدم تغيير IDs والعلاقات التاريخية.
- Doctor Bike يعمل في Compatibility mode ثم Platform mode بنفس النتائج التشغيلية.

### Flutter

- تبديل المحل في تطبيق الإدارة أثناء وجود requests جارية؛ تطبيق العملاء لا يبدل المحل.
- logout/login بحساب مختلف.
- offline branding fallback.
- token expiry والسحب عن بعد.
- deep links والـQR لمتجر ومنتج.

---

## 19. المراقبة والتشغيل

- Logs منظمة تحتوي Store UUID ولا تحتوي أسرارًا.
- Error tracking مع tenant tags.
- Metrics: request latency، queue delay، failed jobs، provisioning failures، backup freshness وwebhook failures.
- Health check للمركزي ولكل Tenant دون كشف بياناته.
- تنبيه عند فشل backup أو migration أو webhook routing.
- Runbooks: إنشاء محل، إيقافه، تجديد اشتراكه، restore، rollback ودعم Super Admin.

---

## 20. المخاطر الرئيسية وكيفية تخفيفها

| الخطر | المعالجة |
|---|---|
| 438 migration قد لا تعمل من الصفر | Fresh-install audit على DB معزولة ثم baseline seeder/schema snapshot |
| تسرب بيانات بين المحلات | DB منفصلة + Store-scoped token + isolation tests |
| Controllers تفترض default DB | Tenant middleware قبل الوصول لأي Model ومنع fallback |
| Scheduler/Jobs تعمل على محل خاطئ | Store UUID داخل كل job وإعادة تهيئة/مسح Context |
| تضارب الملفات والكاش | Tenant UUID prefix إجباري |
| الثيم الحالي يعتمد ألوانًا ثابتة | Semantic theme refactor تدريجي مع fallback |
| تطبيق المتجر مثبت على Domain واحد | Runtime Store bootstrap وslug/deep links |
| خلط هوية بناء محل مع محل آخر | Build profiles مرتبطة بـUUID/بيئة وفحص artifact وهوية التثبيت قبل التسليم |
| فقدان القدرة على تحديث تطبيق عميل | سجل package/bundle IDs والإصدارات والتوقيع ونسخة المصدر، وحفظ مفاتيح النشر خارج Git |
| تضارب روابط أو إشعارات التطبيقات المستقلة | ربط موثق لكل app/domain/path وتوجيه FCM حسب التطبيق والمحل والبيئة |
| Webhooks لا تحمل Store id مباشرًا | Central integration routing map |
| تطوير طويل مع استمرار Production | Repos مستقلة وLegacy maintenance + controlled cherry-picks |
| SQL dump يحتوي أسرارًا | لا يدخل Git، وصول محدود، وتدوير Tokens عند الحاجة |
| الدومين الحالي يحمل علامة Doctor Bike | اختيار اسم ودومين عام قبل الإطلاق التجاري |

---

## 21. التقدير الواقعي

لمطور واحد يعمل بتركيز:

- **Pilot محدود**: Doctor Bike + Demo + محل تجزئة خارجي، مع أهم الوظائف فقط: نحو 12–16 أسبوعًا.
- **إصدار تجاري مستقر**: التطبيقات الثلاثة، Branding، Provisioning، Backups، التكاملات، الأمن والاختبارات: نحو 16–22 أسبوعًا.
- الأرقام أعلاه تقدير النسخة1.0 قبل اعتماد التطبيقات المستقلة، وليست تقديرًا معتمدًا للنطاق الجديد. يعاد تقدير المرحلة8 والبناء والتوقيع والتكاملات والتشغيل لكل تطبيق بعد تجربة8أ، مع فصل وقت الهندسة عن انتظار حسابات النشر ومراجعة المتاجر.
- المطاعم والتقارير المجمعة والدومينات الخاصة تظل خارج MVP. تطبيقات متجر مستقلة لكل محل أصبحت ضمن النطاق؛ تطبيق الإدارة يظل موحدًا.

هذه مدة هندسية وليست موعدًا نهائيًا؛ تُراجع بعد انتهاء المرحلة 1 لأن صلاحية migrations من الصفر هي أكبر مجهول حاليًا.

---

## 22. قرارات مطلوبة من صاحب المشروع قبل نهاية المرحلة 0

- اسم المنتج العام.
- الدومين العام.
- أسماء GitHub repositories ومكانها.
- **محسوم في20 نوفمبر2026:** متجر العملاء تطبيق مستقل لكل محل، بلا اختيار محلات؛ تطبيق الإدارة واحد. قبل نشر كل تطبيق تسجل هوية Android/iOS وحسابات النشر والتوقيع والدعم والخصوصية، ويحدد نطاق Android/iOS لأول Pilot دون افتراض توفر حساباته أو مفاتيحه.
- سياسة الاشتراك: trial، grace period، read-only عند الانتهاء أم إيقاف كامل.
- ما التكاملات المطلوبة لأول Pilot: WhatsApp، Meta، Shiply، Fingerprint، Tuya.
- التخزين والـqueue المستهدفان في Production: S3-compatible/Local وRedis/Database.
- هل تعديل Branding متاح لصاحب المحل أم Super Admin فقط في MVP؟

لا تمنع هذه القرارات بدء تأسيس الكود المحايد، لكنها مطلوبة قبل إطلاق Pilot.

---

## 23. الاستكمال الحالي ومرجع مهمة التأسيس

### نقطة الاستكمال بعد القرار الجديد

اقرأ PHASE8_COMPLETION_TASKS_AR.md وPHASE8B_CATALOG_ACCOUNT_REPORT_AR.md أولًا ثم تقارير Reviews/Related/Product/Home وworklist وexit checklist وADR0006 وخطة الإصدارات، وافحص الحالة الحالية. الطلب الجاري إكمال كل8 الممكن محليًا، مع كوميتات مرحلية، ثم فحص Android على الهاتف عند توصيله. iOS لاحقًا بقرار المستخدم. التجزئة والجملة وحد أدنى قابل للضبط لكل منتج متطلبان صريحان؛ لا تجزئة فقط أو مضاعفات5، ولا حذف هذه الفجوة من MVP. G26 وG11/G07 وG24 مكتملة محليًا بالتقارير؛ راجع PHASE8B_WHOLESALE_POLICY_AR.md لقرار صاحب المحل في القنوات/الكمية/الأهلية، G13/G15 مكتملان محليًا وفق PHASE8B_SHIPPING_REPORT_AR.md، G14 مكتمل محليًا وفق PHASE8B_CHECKOUT_STEPS_REPORT_AR.md، وG12/G17 صور الحساب والدعم مكتملة محليًا وفق PHASE8B_PRIVATE_IMAGES_REPORT_AR.md، حسم المستخدم G16: الإلغاء قبل التسليم فقط؛ لا إلغاء للمرتجع أو التسليم الجزئي وفق PHASE8B_CANCELLATION_POLICY_AR.md. G04 الفيديو مكتمل محليًا وفق PHASE8B_PRODUCT_VIDEO_REPORT_AR.md. جزءG23 استعادة تأكيد الطلب عبر إعادة التشغيل مكتمل محليًا وفق PHASE8B_CONFIRMATION_JOURNAL_REPORT_AR.md. بقيةG23 الإقلاع والتحديث والترحيب والإغلاق مكتملة محليًا وفق PHASE8B_STARTUP_POLICY_REPORT_AR.md، ومعها محرر معلومات المحل والصيانة في الإدارة الجديدة. ثم نفذ بقية الهيدر والحملات والتدقيق والبوابات وفق القائمة. ملف التميز في store_profiles/altamayoz/profile.json بدومين placeholder وشعار PNG الأصلي؛ لا تفعيله على بيانات Doctor Bike أو نشره ضمنيًا. حافظ على auth/root/UUID/slug وملكية الأفعال وrevision/UUID replay وسلطة السعر/المخزون، ولا Legacy/global clients من أجل التصميم. الأعلام مغلقة افتراضيًا، وفحوص DB محصورة بـphpunit.phase8-memory.xml مع central :memory: ومتجرين named RAM. قاعدة محفوظة/MySQL ودومين تجربة واعتماد OS وفحص الهاتف ليست مثبتة. لا تعديل المشاريع الأصلية؛ تعديل إدارة المنصة الجديد لإعداد الحد الأدنى مطلوب مع الحفاظ على الإدارة والتصميم الموحدين. Sender/Worker/FCM/Shiply/realtime ضمن9؛ نقل/Pilot/نشر ضمن10 بطلب صريح. لا Push أو نشر أو نسخ SQL/بيانات حقيقية، ولا إعلان اكتمال8 قبل إنهاء قائمتها.

### أول مهمة تأسيسية — مرجع تاريخي فقط

نفذ **المرحلة 0 فقط**، ولا تبدأ multi-tenancy بعد.

### المطلوب من أول مهمة

1. إعادة التحقق من المسارات وGit status والـSHAs الثلاثة.
2. اقتراح أسماء نهائية للمجلدات والـrepositories بناء على اسم المنتج إن تم اختياره.
3. إنشاء clones محلية منفصلة مع الحفاظ على التاريخ، بعد موافقة المستخدم على الأسماء.
4. عدم تغيير Remotes أو Push قبل موافقة صريحة.
5. عدم نسخ `.env` أو SQL أو build artifacts أو uploads.
6. إضافة وثيقة ADR أولية في الـBackend الجديد للقرارات: database-per-store، central identity + local user projection، three-repository architecture، وتطبيق إدارة موحد مع تطبيق متجر مستقل لكل محل من كود مشترك وفق ADR0006 الذي يستبدل قرار0004 القديم.
7. تشغيل فحوص read-only/build-safe مناسبة وتقديم baseline report.
8. تسليم Commit محلي منفصل للمرحلة 0 فقط إذا طلب المستخدم Commit.

### رسالة التأسيس القديمة — لا تستخدم لاستكمال المرحلة8

```text
اقرأ الملف كاملًا:
C:\Users\Hazem\Downloads\DOCTOR_BIKE_SAAS_EXECUTION_HANDOFF_AR.md

هذه وثيقة المصدر للمشروع. ابدأ بتنفيذ المرحلة 0 فقط.
أعد التحقق من الكود الحالي قبل أي تعديل، وحافظ على المشاريع القديمة دون تغيير.
لا تستورد أو تعدّل قاعدة البيانات، ولا تضع ملف SQL أو .env أو أي أسرار في Git.
لا تعمل Push أو نشر. اعرض لي أولًا حالة الريبوهات، أسماء ومسارات النسخ الجديدة المقترحة، وأي تعارض وجدته، ثم نفذ ما هو آمن ضمن المرحلة 0.

أحدث SQL للقراءة فقط:
C:\Users\Hazem\Downloads\u227071417_dr_bike (10).sql

المصادر الحالية:
C:\laragon\www\doctor-bike
C:\flutter_projects\doctorbike
C:\flutter_projects\doctorbike_store
```

---

## 24. تعريف نجاح المشروع

يعتبر التحويل ناجحًا عندما يمكن إنشاء محل جديد، وتسجيل مالكه وموظفيه على تطبيق الإدارة الموحد، ثم معالجة طلب متجره وبناء ونشر تطبيق عملاء مستقل باسمه وأيقونته ومعرفاته وتوقيعه وإصداراته. تبقى قاعدة وملفات وCache وJobs ونسخ احتياطية وجلسات عملاء كل محل معزولة على الباكند المشترك. لا يستطيع أي مستخدم أو webhook أو task الوصول إلى بيانات خاصة لمحل آخر، مع دعم Super Admin المؤقت الموثق، واستمرار Doctor Bike بنفس تصميمه وسبلاشه ونتائجه المالية والتشغيلية. مصدر المتجر واحد وتحديثاته قابلة لإصدار نسخ العملاء منها؛ لا يلزم repository منفصل لكل عميل.
