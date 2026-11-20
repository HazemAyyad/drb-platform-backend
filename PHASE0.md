# retail-platform — المرحلة 0

نسخة محلية مستقلة من `C:\laragon\www\doctor-bike` بتاريخ 2026-11-19.
الأصل: `cfc6673978cd2c7f60cab44f21de53a3fb0417d8`؛ عدد commits الموروثة: 1072.
الفرع: `codex/phase-0-foundation`. لا يوجد remote، ولا commit جديد للمرحلة 0.

هذه مرحلة عزل الكود وتجهيز الفحص فقط. هوية التطبيق وعناوين API وFirebase client configuration الموروثة لا تزال تخص Doctor Bike؛ لا تشغّل التطبيق على بيانات حقيقية. تغييرات العزل والهوية والثيم مؤجلة لمراحلها.

لم تُنسخ ملفات `.env` أو dependencies أو build outputs من المصدر. يعاد تثبيت dependencies من lockfiles داخل هذه النسخة فقط. بيانات SQL وuploads وserver credentials المتتبعة مستبعدة من ملفات العمل وتظهر كحذف مقصود حتى يطلب المستخدم commit.

تاريخ Git محفوظ دون إعادة كتابة، وقد يحتوي بيانات أو أسرارًا موروثة. اجتياز فحص ملفات العمل لا يعني خلو التاريخ من الأسرار. لا تنشر المستودع قبل معالجة هذا التعارض واختيار حساب GitHub والدومين.

فحص ملفات العمل: `python ci/repository-hygiene.py`.
التقرير المرجعي والقرارات المعمارية في `C:/laragon/www/retail-platform-backend/architecture/`.

متابعة المرحلة 1 موثقة في `architecture/PHASE1_REPORT_AR.md` وفرع تسليمها `codex/phase-1-baseline`. المرحلة 2 موثقة في `architecture/PHASE2_REPORT_AR.md` وفرعها `codex/phase-2-platform-admin`. هذه الصفحة تحتفظ بوصف تسليم المرحلة 0 التاريخي.
