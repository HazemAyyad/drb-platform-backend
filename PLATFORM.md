# retail-platform

المصدر الجديد للمنصة، مستقل عن Doctor Bike. الحالة الحالية: المراحل 0 إلى 5؛ إدارة مركزية، Tenant runtime بنطاق APIs مدقق، تجهيز المحلات والصيانة والاستعادة المعزولة، وهوية مركزية ودعوات وتبديل محلات ودخول دعم مؤقت.

- [تقرير المرحلة 0](architecture/PHASE0_BASELINE_AR.md)
- [تقرير المرحلة 1](architecture/PHASE1_REPORT_AR.md)
- [تقرير المرحلة 2 وإعداد التشغيل](architecture/PHASE2_REPORT_AR.md)
- [تقرير المرحلة 3 والعزل وحدود التشغيل](architecture/PHASE3_REPORT_AR.md)
- [تقرير المرحلة 4 وأوامر التشغيل](architecture/PHASE4_REPORT_AR.md)
- [تقرير المرحلة 5 وعقد API الهوية والدعم](architecture/PHASE5_REPORT_AR.md)

لوحة الإدارة تحت `/platform`. اتصالها `platform` مستقل وإلزامي، ولا يستخدم إعدادات `DB_*` الخاصة بالتشغيل كبديل. `PLATFORM_MODE=legacy` يبقي السلوك التشغيلي السابق؛ `PLATFORM_MODE=platform` يفتح لوحة المنصة وPlatform API تحت `/api/platform` وثلاثة مسارات Tenant بتوكن محل: `POST /api/me` و`GET /api/app/settings` و`POST /api/update/profile` دون رفع ملفات. بقية APIs مغلقة. Flutter لم يربط بالهوية المركزية بعد؛ ذلك من المرحلة 6.

الاختبارات تستخدم SQLite مؤقتًا وMySQL معزولًا. لا تستعمل قاعدة Doctor Bike أو ملف SQL كقاعدة للمحلات الجديدة. اختبار الاستعادة يستخدم فقط أرشيفًا مشفرًا مولدًا من fixtures الاختبار ويستعيده في قاعدة جديدة. التقارير السابقة snapshots تاريخية؛ تقريرا المرحلتين 4 و5 يوضحان حدود التشغيل الحالية وأحدث نتائج التحقق.
