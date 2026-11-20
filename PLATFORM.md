# retail-platform

المصدر الجديد للمنصة، مستقل عن Doctor Bike. الحالة الحالية: تأسيس المنتج، baseline المحل، وإدارة المنصة المركزية (المراحل 0 و1 و2). لا Tenant runtime أو Provisioning آلي حتى الآن.

- [تقرير المرحلة 0](architecture/PHASE0_BASELINE_AR.md)
- [تقرير المرحلة 1](architecture/PHASE1_REPORT_AR.md)
- [تقرير المرحلة 2 وإعداد التشغيل](architecture/PHASE2_REPORT_AR.md)

لوحة الإدارة تحت `/platform`. اتصالها `platform` مستقل وإلزامي، ولا يستخدم إعدادات `DB_*` الخاصة بالتشغيل كبديل. `PLATFORM_MODE=legacy` يبقي السلوك التشغيلي السابق؛ `PLATFORM_MODE=platform` يفتح لوحة المنصة ويغلق APIs التشغيلية إلى حين استكمال العزل.

الاختبارات تستخدم SQLite مؤقتًا وMySQL معزولًا، ولا تستورد dump. لا تستعمل قاعدة Doctor Bike أو ملف SQL كقاعدة للمحلات الجديدة. التقارير السابقة snapshots تاريخية؛ تقرير المرحلة 2 يوضح commits الجديدة والحدود الحالية.
