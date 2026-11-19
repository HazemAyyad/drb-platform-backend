# تقرير المرحلة 0 — retail-platform

التاريخ: 19–20 نوفمبر 2026. المرجع: `DOCTOR_BIKE_SAAS_EXECUTION_HANDOFF_AR.md`، إصدار 1.0، تمت قراءته كاملًا.

## النطاق المنفذ

تأسيس ثلاث نسخ محلية مستقلة محفوظة التاريخ. لم يبدأ تنفيذ multi-tenancy أو تغيير قواعد البيانات أو التطبيق التشغيلي. طلب المستخدم الحالي أجاز اقتراح الأسماء ثم إنشاء النسخ بالاسم المؤقت `retail-platform`؛ لم يُعامل نص الرسالة الجاهزة داخل الخطة كطلب منفصل.

## المصادر الحالية والنسخ الجديدة

| الجزء | مصدر Legacy | الفرع الأصلي | SHA عند البدء | النسخة الجديدة | commits على HEAD |
|---|---|---|---|---|---:|
| Backend | `C:/laragon/www/doctor-bike` | `main` | `cfc6673978cd2c7f60cab44f21de53a3fb0417d8` | `C:/laragon/www/retail-platform-backend` | 1072 |
| Admin | `C:/flutter_projects/doctorbike` | `main` | `471c3afbaf2f7bdae3e4f021cf15b90bbb56f9b8` | `C:/flutter_projects/retail-platform-admin-app` | 858 |
| Store | `C:/flutter_projects/doctorbike_store` | `master` | `bca71c6e6fed95bc879b3179a4f7583da504b465` | `C:/flutter_projects/retail-platform-store-app` | 70 |

الـBackend وتطبيق الإدارة نظيفان عند البدء. تطبيق المتجر يحتوي `?? android/build/` فقط. الـSHAs في الخطة أقدم بالنسبة للـBackend والإدارة؛ استُخدمت الحالة الفعلية الحالية.

كل نسخة على `codex/phase-0-foundation`. لا remotes في النسخ الجديدة، و`push.default=nothing`. كل نسخة تملك Git objects مستقلة دون hardlinks أو alternates. احتُفظ بمراجع المصدر تحت `refs/legacy/` إضافة إلى الفروع وtags المنسوخة، دون إعداد اتصال بالمستودعات القديمة.

## عزل البيانات والإعدادات

- أُنشئت النسخ دون checkout أولي، واستُبعدت ملفات SQL وserver credentials وuploads وbuild outputs قبل materialization، ثم أزيل إعداد sparse checkout حتى تظهر الاستبعادات كتغييرات حذف عادية قابلة للمراجعة.
- استُبعد 1261 ملفًا متتبعًا من ملفات عمل الـBackend: ملفات SQL، حساب خدمة Firebase، وصور ومرفقات تشغيلية من public. أصول الواجهة الثابتة باقية. استُبعد ملفان مولدان ضمن `macos/Flutter/ephemeral/` من تطبيق المتجر.
- لم يُفتح SQL dump الخارجي ولم يُستورد أي SQL. لم يُنسخ `.env` أو `vendor` أو `node_modules` أو caches أو build outputs أو uploads من المصادر. dependencies الحالية نُصبت مجددًا من lockfiles داخل النسخ الجديدة فقط.
- `.env.example` الجديد خالٍ من قيم الاعتماد الفعلية، يستخدم `retail-platform.test` محليًا، وSQLite `:memory:`، وmail/cache/session معزولة محليًا. ليس هذا اختيارًا لبنية Production ولا تأسيسًا لقاعدة مركزية.
- أضيفت ignore rules للبيئات والأسرار والنسخ الاحتياطية وSQL وuploads ومخرجات البناء والمجلدات المولدة. عولج محرف NUL الموروث داخل `.gitignore` لتطبيق الإدارة.
- بقيت أسماء Flutter packages وapplication IDs وواجهات API وهوية Doctor Bike وFirebase client configurations الموروثة؛ تغييرها في مراحلها. إعداد Firebase الخاص بالعميل ليس server service-account credential.

## القرارات المعمارية

الملفات داخل `architecture/decisions/` توثق أربعة قرارات، دون تنفيذ runtime:

1. database-per-store مع قاعدة مركزية للمنصة.
2. central identity وربط المستخدم المركزي بالمستخدم المحلي مع حفظ IDs التاريخية.
3. ثلاثة مستودعات مستقلة وLegacy للصيانة ونقل الإصلاحات الضرورية لاحقًا بcommits واضحة.
4. APK موحد للإدارة وآخر للمتجر، مع branding وstore context لاحقًا.

## الفحوص وCI

الأدوات المستخدمة: PHP 8.3.33، Laravel 13.39.0 المقفل، PHPUnit 12.5.42، Pint 1.32.1، Flutter 3.47.7 وDart 3.13.5.

`composer install --no-interaction --prefer-dist --no-scripts --no-plugins` نجح من lockfile. امتداد zip غير مفعّل في PHP المحلي؛ استُخدم `php -d extension=zip` للأوامر اللازمة فقط دون تعديل php.ini.

`flutter pub get --enforce-lockfile` نجح للتطبيقين؛ لم تُحدث lockfiles. الفحص الأول بتوازي Flutter الافتراضي أثقل الموارد وأُوقف؛ اعتُمد `--concurrency=2` لتقليل الضغط، دون تغيير نطاق الاختبارات. أضيف معامل التوازي إلى wrapper المتجر في النسخة الجديدة فقط.

كشف تحليل الإدارة خطأً موروثًا في fixture الاختبار `test/product_sale_status_test.dart`: constructor صار يتطلب `refreshVersion`. أضيف `refreshVersion: 0` لاستدعاء الاختبار في النسخة الجديدة فقط، دون تعديل كود التطبيق أو تخفيف assertions. أُجري فحص موجه لهذا الملف بعد التصحيح؛ نتيجة الجولة الكاملة السابقة محفوظة منفصلة ولا تُعرض كأنها أعيدت بالكامل بعده.

| الفحص | النتيجة |
|---|---|
| repository-hygiene.py على ملفات العمل للمشاريع الثلاثة | 0 findings بالقواعد المحددة |
| PHPUnit allowlist دون application boot | 20 اختبارًا و100 assertion ناجحة |
| PHP lint | 1469 ملفًا، دون أخطاء syntax |
| Pint --test | اكتمل بنتيجة fail؛ مخالفات تنسيق في 443 ملفًا موروثًا؛ لم يعدّل الملفات |
| Flutter Admin analyze | 130 ملاحظة في الجولة الكاملة، منها خطأ fixture واحد؛ بعد تصحيحه نجح تحليل الملف الموجه دون ملاحظات؛ لم تعاد الجولة الكاملة |
| Flutter Admin tests | الجولة الكاملة قبل تصحيح fixture: 310 ناجحة و12 إخفاقًا؛ الملف المصحح أُعيد منفردًا ونجحت اختباراته الخمسة |
| Flutter Store analyze | ناجح؛ No issues found |
| Flutter Store tests | 536 اختبارًا ناجحًا؛ All tests passed |

CI الجديد يجري hygiene وPHP lint وPint واختبارات PHP المحددة، وFlutter analyze/test. اختبارات PHP تستعمل bootstrap للـautoload فقط دون Laravel boot أو migrations أو خدمات DB. Pint فحص غير مانع مؤقتًا بسبب baseline التنسيق الموروث، وحد خطوته في CI عشر دقائق؛ محاولته المحلية استغرقت أكثر من 40 دقيقة واكتملت قبل محاولة إيقافها، ونتيجتها محفوظة في `.phase0/pint-result.json`. Flutter analyze يعرض الملاحظات والتحذيرات ويفشل عند الأخطاء (`--no-fatal-infos --no-fatal-warnings`). لا release build أو APK أو نشر أو secrets provisioning ضمن CI المرحلة 0. CI معرف محليًا ولم يُشغل على GitHub.

إخفاقات الجولة الكاملة للإدارة تشمل: golden وتخطيط media skeleton في محرر المتجر، حالتين لتوقعات purchase details، سبع حالات لاختيار الشريك الموحد، وخطأ compile للـfixture المذكور أعلاه. كود التشغيل والاختبارات الخاصة بالإخفاقات الأخرى مطابقان للمصدر؛ لم تُجر إصلاحات سلوكية أو تحديث golden ضمن المرحلة 0. هذه ملاحظات baseline وليست نتائج خضراء أو موافقة إطلاق.

السجلات المحلية تحت `.phase0/` بكل نسخة، وهي ignored. تقرير بصمات المقارنة: `architecture/phase0-verification.json`. لم تُشغّل الاختبارات داخل Legacy؛ مقارنة المصدر في النسخ الجديدة تثبت عدم تغيير كود التشغيل، مع السماح باختلاف CRLF/LF فقط.

## تعارض الأسرار التاريخية وبوابة القبول

Git history الموروث يتضمن ملف Firebase service account المتتبع وملفات SQL وuploads وإعداد توكن غير فارغ داخل `.env.example` القديم. أُزيلت هذه العناصر من ملفات العمل الجديدة أو نُظف المثال، لكن لم يُعد كتابة التاريخ ولم يُدّع خلوه من الأسرار. فحص hygiene فحص أنماط محلي محدود، وليس تدقيقًا شاملًا لكل credentials أو لكل commits.

لذلك تبقى عبارة «لا أسرار في Git» غير محققة للتاريخ الموروث. قبل أي مشاركة أو Push يلزم قرار بشأن التاريخ وتنظيفه أو إبقائه خاصًا، ومعالجة الاعتماد الموروث بما يشمل تدوير المفاتيح المتأثرة وفق صلاحية مستقلة. لم يُغير أي مفتاح أو حساب خارجي هنا.

## قرارات مؤجلة وحدود التسليم

أُنجز تأسيس المرحلة 0 محليًا. بوابة القبول ليست خضراء بالكامل: أسرار التاريخ الموروث باقية، والجولة الكاملة لاختبارات الإدارة سجلت الإخفاقات المذكورة، وPint سجل مخالفات التنسيق. لم يُدّع نجاح هذه البنود ولم تُتجاوز إلى المرحلة التالية.

- الاسم `retail-platform` مؤقت. الدومين العام وحساب GitHub وأسماء repos النهائية لم تُحسم؛ `retail-platform.test` للتطوير المحلي فقط ولا ادعاء بتوفر دومين تجاري.
- الاشتراك وtrial وgrace period، تكاملات Pilot، queue/storage الإنتاجية وصلاحية تعديل Branding ما زالت قرارات مؤجلة بحسب الخطة؛ لا حاجة لحسمها لتأسيس النسخ المحلية.
- لا import أو migration أو seeding أو database provisioning أو اتصال Production أو Push أو نشر.
- لا commit جديد للمرحلة 0؛ التغييرات متروكة للمراجعة لأن المستخدم لم يطلب commit.
- لم تبدأ المرحلة 1 أو أي معالجة لمسارات التسجيل أو test/deploy أو بناء multi-tenancy.
