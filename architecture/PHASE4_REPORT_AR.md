# تقرير المرحلة 4 — تجهيز المحلات والصيانة والاستعادة

2026-11-20، تنفيذ محلي على فرع `codex/phase-4-tenant-operations` في نسخة الباكند الجديدة. لم يعدل أي Repo أصلي، ولم يجر Push أو نشر أو استيراد dump Doctor Bike. كل إنشاء قواعد أو استعادة أثناء التحقق كان على خادم الاختبار المستقل داخل `.phase1/mysql-data` بمنفذ 33317.

## ما أصبح متاحًا

تبدأ العملية من محل draft ومالك Platform موجود واشتراك إداري صالح. Job مركزية تنشئ قاعدة فارغة وحساب قاعدة خاصًا بها، وتشغّل ملفات migrations الـ439 وTenantBaselineSeeder، ثم تنشئ مستخدم المالك المحلي بعضوية owner، ومساحة ملفات `tenants/{store_uuid}` وBranding افتراضي. لا تنسخ password hash المركزي إلى المحل؛ كلمة المرور المحلية عشوائية وغير معروضة، والوصول التشغيلي عبر توكن المنصة. ينتهي التجهيز بفحوص schema والإعدادات والصلاحيات والمالك والمنتجات والاشتراك، ثم تصبح الحالة active.

أثبت الاختبار أيضًا فتح `/api/me` و`/api/app/settings` الحقيقيين بتوكن المالك بعد التجهيز. المنتجات خالية عند الإنشاء، والمتجر وCheckout غير مفعلين. Store bootstrap العام وتدفق اختيار المحل وواجهات Flutter خارج المرحلة 4.

الأوامر عبر CLI وطابور مركزي فقط؛ لا تشغل أعمال التجهيز أو النسخ داخل HTTP. لم تضف صفحات إدارة تشغيلية لهذه العمليات أو auto-scheduling أو نقل محلات قديمة.

## السجل والحالات

أضيفت ستة جداول مركزية: `tenant_operation_runs` و`tenant_database_resources` و`tenant_schema_versions` و`store_brandings` و`platform_jobs` و`platform_failed_jobs`. أصبح العدد المركزي 17 بما فيه migrations. جُمعت سجلات provisioning/migration/backup/restore المقترحة في سجل عمليات واحد بفصل `kind`، ومفتاح idempotency فريد لكل محل ونوع؛ هذا يقلل تكرار منطق الحالات والمحاولات.

السجل يحتفظ بالحالة queued/running/failed/succeeded، والخطوة والمحاولات وأوقاتها ورمز خطأ منقح. تعاد نفس العملية بنفس UUID ومواردها بعد الفشل؛ يمنع بدء عملية جديدة قبل استكمال السابقة. تمنع إعادة تنفيذ عملية ناجحة أو تغيير payload مع نفس المفتاح. كل الطلبات والنجاحات والإخفاقات وحذف النسخ المنتهية تسجل Audit.

الفشل لا يحذف قاعدة أو حسابًا أو ملفات تلقائيًا. يبقى المحل provisioning أو maintenance، فيرفض Tenant runtime الوصول حتى اكتمال retry. الاستعادة استثناء: تعمل دائمًا على sandbox جديدة ولا تغير حالة المحل أو اتصال التشغيل. لا توجد عملية in-place restore أو cutover أو DROP DATABASE في الخدمة. معالجة مورد غير مكتمل أو إلغاؤه نهائيًا إجراء مشغل منفصل؛ لا توجد سياسة حذف آلي للموارد.

تولّد أسماء القواعد والحسابات من UUID المورد، ويُحفظ ملف الاتصال مشفرًا. تمنع مصادفة قاعدة موجودة غير مملوكة، ويضاف marker بهوية المورد والمحل قبل migrations. يتحقق من الهوية عند الصيانة؛ لا تتبنى الخدمة قواعد موجودة مثل Doctor Bike. تُهرب underscores في MySQL GRANT حتى تكون الصلاحيات لاسم قاعدة واحد حرفيًا. حساب البنية التحتية منفصل عن حساب التشغيل؛ لا يحصل مستخدم المحل على صلاحيات مركزية أو صلاحيات محل آخر.

نافذة الانقطاع بين CREATE DATABASE وتسجيل نجاحه مركزيًا تفشل بأمان عند retry وتحتاج مراجعة مشغل؛ لا يُتبنى مورد مجهول لتجاوز هذه النافذة. DDL في MySQL غير قابل للتراجع كـtransaction واحدة؛ الاستكمال بالـmigrations idempotent ومورد محفوظ، وليس rollback شكليًا لكل DDL.

## حدود الطلب والصيانة

تتشارك الطلبات التشغيلية وJobs قفل MySQL مسمى لكل محل على الاتصال المركزي. ينتظر العامل إعادة المحاولة عند التزاحم، ويعيد HTTP رمز 409 `tenant_operation_busy`. يبقى القفل حتى التنظيف ولا يعتمد على TTL قد ينتهي أثناء عملية طويلة. ينظف Job الاتصال والمستخدم وTenantContext وlocale والسجلات في finally؛ لا تحمل payload إلا UUID المحل والعملية.

هذه البداية تسلسل الطلبات داخل المحل لضمان ثبات الملفات والقاعدة أثناء الصيانة؛ يجب قياس الأداء وتحسين سياسة الأقفال قبل التوسع. يلزم أن تستخدم كل عمليات الكتابة المستقبلية نفس حدود المحل. أغلقت الـLegacy Scheduler بالكامل في وضع المنصة لأنه لا يحمل Store UUID؛ لم تحول وظائفه التجارية إلى dispatcher بعد. Octane المتزامن والتكاملات وبقية Jobs ورفع ملفات Legacy لا تزال غير معتمدة، والمسارات المغلقة في المرحلة 3 بقيت مغلقة.

## النسخ والاستعادة

النسخة تخص قاعدة المحل وملفاته فقط: SQL مولد بأداة mysqldump، وmanifest بهوية المحل والنسخة وقائمة migrations وأعداد الجداول وMySQL table checksums وhash/size لكل ملف. لا تدخل ملفات client credentials المؤقتة في الأرشيف. تشفر Zip بتدفق libsodium XChaCha20-Poly1305 ومفتاح مستقل 32-byte خارج Git، مع authenticated final tag وSHA-256 وsize في السجل. يلزم الاحتفاظ بمفتاح النسخ وAPP_KEY بصورة آمنة مستقلة؛ فقدانهما يمنع الاستعادة وفك ملفات الاتصال.

تفك الاستعادة الأرشيف داخل workspace خاص، وتتحقق من manifest/checksums وحدود الحجم والمسارات، ثم تستعيد SQL بحساب جديد لا يملك إلا قاعدة الهدف الجديدة. تنسخ الملفات إلى sandbox خاصة بالعملية، وتقارن قيم الجداول بـCHECKSUM TABLE، والأعداد، والمigrations وكل hash ملف قبل تعليم النسخة أنها اختبرت. لا تستبدل قاعدة التشغيل أو ملفاتها. أثبت الاختبار retry بعد الانقطاع عقب استعادة SQL؛ أعيد استخدام المورد نفسه وبقي المحل الأصلي والمحل الثاني دون تعديل.

ترفض النسخ views وtriggers وroutines/events وجداول غير InnoDB حتى لا تنتج نسخة ناقصة أو غير متسقة. الجذور خارج public، منفصلة عن بعضها، وترفض symlinks وpath traversal. يعتمد أمان ملفات Windows الخاصة أيضًا على ACL حساب الخدمة؛ إعداد خادم الويب يجب أن يكون document root فيه `public/`. تنظيف workspace يتحقق من المسار المطلق والـUUID قبل الحذف.

Retention الافتراضي 30 يومًا. أمر prune صريح يحذف artifacts المنتهية فقط بعد التحقق من hash، ويحفظ السجل وآخر نسخة ناجحة للمحل. لا يوجد حذف تلقائي أو تخزين خارج الخادم أو اعتماد للاستعادة الكاملة للمنصة المركزية؛ النسخ المركزية المستقلة وخطة Disaster Recovery الكاملة يلزم اعتمادهما قبل الإنتاج. حد الأرشيف/المحتوى المفكوك الافتراضي 10 GiB و100000 ملف عند الاستعادة.

## إعداد التشغيل لاحقًا

التشغيل معطل افتراضيًا. في بيئة جديدة مخصصة، بعد تجهيز قاعدة المنصة وتشغيل `platform:migrate`:

1. اضبط `PLATFORM_MODE=platform` و`TENANT_OPERATIONS_ENABLED=true` وحساب البنية التحتية `TENANT_PROVISIONER_*`، منفصلًا عن حساب `PLATFORM_DB_*`. امنحه CREATE USER وصلاحيات schema بالـprefix المحجوز `rtp_` مع GRANT OPTION فقط؛ أعطِ كل مستخدم محل صلاحيات قاعدته وحدها. لا تستخدم حسابًا يمس قواعد Legacy.
2. اضبط `TENANT_DATABASE_ACCOUNT_HOST` المناسب لشبكة التطبيق، ومساري mysql/mysqldump، ومفتاح `TENANT_BACKUP_KEY` مستقل base64 عشوائي بطول 32 bytes. PHP يحتاج zip وsodium. احمِ جذور الملفات والنسخ بـACL، واضبطها في `config/tenant_operations.php` حسب البيئة.
3. جهز Organization وStore draft ومالك Platform غير Super Admin واشتراكًا صالحًا. أدوات إنشاء حسابات العملاء والدعوات من المرحلة 5؛ أمر create-admin مخصص لـSuper Admin وليس مالك المحل.
4. شغّل العامل المعزول وأرسل العملية المطلوبة:

```powershell
php artisan queue:work platform --queue=tenant-operations --tries=3 --timeout=1800
php artisan platform:tenant provision STORE_UUID --owner=OWNER_UUID --key=onboarding-v1 --force
php artisan platform:tenant status STORE_UUID --run=RUN_UUID
php artisan platform:tenant retry STORE_UUID --run=RUN_UUID --force
php artisan platform:tenant migrate STORE_UUID --key=release-identifier --force
php artisan platform:tenant backup STORE_UUID --key=backup-identifier --force
php artisan platform:tenant restore STORE_UUID --backup=BACKUP_RUN_UUID --key=restore-test-identifier --force
php artisan platform:tenant prune STORE_UUID --force
```

مهلة العملية 1800 ثانية وretry_after للطابور 2100، وثلاث محاولات بتأخير 30 ثم120 ثانية. تعطل العامل أثناء running يسمح باستكمال العملية عندما يعاد تسليم Job ويُحرر قفل اتصال العملية السابقة. `platform_failed_jobs` و`queue:failed` للمراقبة؛ لا تشغل worker للـLegacy queue في وضع المنصة.

## التحقق المحلي

| الفحص | النتيجة |
|---|---|
| المرحلة 4 SQLite | 14 حالة منفذة، 87 assertions؛ اختبار fresh MySQL فقط متجاوز عمدًا |
| المرحلة 4 MySQL 8.4.3 | 15 اختبارًا، 176 assertions؛ شملت التجهيز الكامل لمحلين، retry والتشفير والاستعادة والقيم والملفات وretention |
| المرحلة 3 SQLite / MySQL | 23/341 و23/364 |
| المرحلة 2 SQLite / MySQL | 15/1189 و15/520 |
| المرحلة 1 | 14/2099؛ 439 migration و290 جدولًا في baseline الأصلي |
| المرحلة 0 | 20/100 |

المحل المُجهز يحتوي 291 جدولًا: 290 من baseline وmarker ملكية إضافي، دون تغيير baseline الموروث نفسه. حساب البنية التحتية في الاختبار ليس root ومقيد بـprefix الموارد الجديدة، وكل حساب تشغيل مقيد بقاعدته؛ أثبت الاختبار فشل SELECT من A على B. سجلت فروق ID والـtokens والكاش في المرحلة 3 دون regressions.

اختبارات المرحلة 4 ترفض أي إعداد MySQL خارج localhost وschema مركزية تجريبية محددة وحسابات غير root. تنظيفها يخص سجلات هذه القاعدة فقط، وتبقى قواعد الموارد داخل datadir التجريبي المعزول دون DROP. ملفات credentials والسجلات وartifacts مجهولة لـGit. أضيف CI منفصل للتجهيز والاستعادة؛ لم ينفذ GitHub Actions خارجيًا.

تبقى ملاحظات التاريخ الموروث والأسرار التاريخية وفروق schema الموثقة سابقًا قائمة. هذا إنجاز محلي لبوابة المرحلة 4، وليس نشرًا أو نقل Doctor Bike أو تصريحًا لتشغيل محلات حقيقية. المرحلة التالية 5: الهوية متعددة المحلات والدعوات وتبديل المحل ودخول الدعم المؤقت.
