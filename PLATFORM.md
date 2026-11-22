# retail-platform

المصدر الجديد للمنصة، مستقل عن Doctor Bike. الحالة الحالية: الباكند حتى المرحلة7؛ إدارة مركزية، Tenant runtime بنطاق APIs مدقق، تجهيز المحلات والصيانة والاستعادة المعزولة، وهوية مركزية ودعوات وتبديل محلات ودخول دعم مؤقت وBranding بإصدارات.

القرار الحالي: تطبيق الإدارة واحد، وتطبيق متجر العملاء مستقل لكل محل من كود مشترك. تحقق بناء Android في8أ؛ أضيف في8ب الكتالوج العام ثم تسجيل الزبون وجلسة معزولة داخل قاعدة متجره، مع حفظ التوكن الآمن في Flutter حسب البيئة/UUID. مسارا التصفح والمصادقة معطلان افتراضيًا، والسلة والمفضلة والطلبات ما زالت لاحقة. نجح32 اختبار Backend/5957 assertions في RAM فقط، دون بيانات Doctor Bike حقيقية أو قاعدة محفوظة. [تقرير الجلسات](architecture/PHASE8B_CUSTOMER_AUTH_REPORT_AR.md)، [تقرير الكتالوج التاريخي](architecture/PHASE8B_CATALOG_REPORT_AR.md)، [الخطة الحالية](architecture/EXECUTION_HANDOFF_AR.md)، [ADR0006](architecture/decisions/0006-per-store-customer-apps.md).

تقدم8أ: نجح بناء وفحص تطبيقَي Android مستقلين، وأضيف مخطط طلبات التطبيقات وبوابة المالك ومراجعة المنصة. نجح فحصها الوظيفي في SQLite بالذاكرة فقط بعد موافقة المستخدم:11 اختبارًا و1685 assertions، وأصلح خطأ عرض pagination. تبقى **معطلة افتراضيًا** حتى إعداد وفحص قاعدة بيئة التشغيل؛ لا تحقق MySQL أو تشغيل لعملاء فعليين. [تقرير8أ والحدود المثبتة](architecture/PHASE8A_REPORT_AR.md). فحص8ب يضم الاختبارات السابقة مع كتالوج مصطنع لمتجرين في RAM فقط؛ لا بيانات Doctor Bike حقيقية.

- [تقرير المرحلة 0](architecture/PHASE0_BASELINE_AR.md)
- [تقرير المرحلة 1](architecture/PHASE1_REPORT_AR.md)
- [تقرير المرحلة 2 وإعداد التشغيل](architecture/PHASE2_REPORT_AR.md)
- [تقرير المرحلة 3 والعزل وحدود التشغيل](architecture/PHASE3_REPORT_AR.md)
- [تقرير المرحلة 4 وأوامر التشغيل](architecture/PHASE4_REPORT_AR.md)
- [تقرير المرحلة 5 وعقد API الهوية والدعم](architecture/PHASE5_REPORT_AR.md)
- [تقرير المرحلة 7 وهوية المحلات](architecture/PHASE7_REPORT_AR.md)

لوحة الإدارة تحت `/platform`. اتصالها `platform` مستقل وإلزامي، ولا يستخدم إعدادات `DB_*` الخاصة بالتشغيل كبديل. `PLATFORM_MODE=legacy` يبقي السلوك التشغيلي السابق؛ `PLATFORM_MODE=platform` يفتح لوحة المنصة وPlatform API تحت `/api/platform` وثلاثة مسارات Tenant بتوكن محل: `POST /api/me` و`GET /api/app/settings` و`POST /api/update/profile` دون رفع ملفات. بقية APIs التشغيلية وStore APIs مغلقة. ربط Flutter Admin بالهوية المركزية وفحص الهاتف من المرحلة6، وواجهات branding المركزية العامة/الخاصة من المرحلة7 لا تفتح بيانات الأعمال.

تعليمات المراحل التاريخية قد تذكر SQLite مؤقتًا وMySQL معزولًا؛ التفويض الحالي للاختبارات محصور بالذاكرة فقط عبر `phpunit.phase8-memory.xml`. لا تنفذ اختبارات قواعد محفوظة أو MySQL أو استعادة دون تفويض جديد، ولا تستعمل قاعدة Doctor Bike أو ملف SQL كقاعدة للمحلات الجديدة. أحدث نطاق الكتالوج العام في تقرير8ب؛ بقية Store APIs تبقى مغلقة.
