# retail-platform

المصدر الجديد للمنصة، مستقل عن Doctor Bike. الحالة الحالية: تأسيس المنتج، baseline المحل، إدارة المنصة المركزية، وTenant runtime بنطاق APIs مدقق (المراحل 0 إلى 3). لم يبدأ Provisioning الآلي بعد.

- [تقرير المرحلة 0](architecture/PHASE0_BASELINE_AR.md)
- [تقرير المرحلة 1](architecture/PHASE1_REPORT_AR.md)
- [تقرير المرحلة 2 وإعداد التشغيل](architecture/PHASE2_REPORT_AR.md)
- [تقرير المرحلة 3 والعزل وحدود التشغيل](architecture/PHASE3_REPORT_AR.md)

لوحة الإدارة تحت `/platform`. اتصالها `platform` مستقل وإلزامي، ولا يستخدم إعدادات `DB_*` الخاصة بالتشغيل كبديل. `PLATFORM_MODE=legacy` يبقي السلوك التشغيلي السابق؛ `PLATFORM_MODE=platform` يفتح لوحة المنصة وثلاثة مسارات Tenant فقط بتوكن خاص بالمحل: `POST /api/me` و`GET /api/app/settings` و`POST /api/update/profile` دون رفع ملفات. بقية APIs مغلقة. إصدار التوكن خدمة داخلية؛ تسجيل الدخول المركزي للموبايل واختيار المحل من المرحلة 5.

الاختبارات تستخدم SQLite مؤقتًا وMySQL معزولًا، ولا تستورد dump. لا تستعمل قاعدة Doctor Bike أو ملف SQL كقاعدة للمحلات الجديدة. التقارير السابقة snapshots تاريخية؛ تقرير المرحلة 3 يوضح الحدود الحالية وأحدث نتائج التحقق.
