# اعتماد تطبيق DRB للأجهزة الذكية

يستخدم DRB معرّف Android مستقلًا: `com.retailplatform.admin`.

مفاتيح SDK وملف security-algorithm المنسوخان حاليًا يطابقان المصدر القديم، لكن هذا وحده لا يثبت قبول الحزمة الجديدة. توثيق Tuya يطلب مطابقة packageName وتسجيل SHA-256. لا يُعد نجاح compile أو اختبار MethodChannel إثبات تسجيل دخول حقيقي.

- بصمة شهادة نسخة المعاينة83 المقروءة، وليست إثبات توقيع الإصدار النهائي: `6b4e3645fc16884962bbe67b0474ea2de48e8c19f5811640d6f18ad1588cb804`.
- يلزم اعتماد معرّف DRB وتوقيعه النهائي في حساب Tuya بالطريقة التي تحافظ على مستخدمي وأجهزة دكتور بايك القائمين. لا يغيّر تعريف التطبيق الأصلي أو توقيعه.
- يحتفظ ربط الخادم الخاص بدكتور بايك بتعيينات UID وكلمات SDK المشتقة للحسابات المنقولة. لا تنسخ APP_KEY الأصلية إلى إعداد التطبيق الجديد؛ تحفظ التعيينات المشفرة فقط.
- هوية SDK للمستخدمين الجدد والمحلات الأخرى تتضمن UUID المحل، فلا يعاد استعمال doctorbike_user_{id} تلقائيًا.
- لا إنشاء حساب SDK مستقل عشوائيًا ثم اعتباره متصلًا بالأجهزة الأصلية؛ يلزم تأكيد نطاق المستخدمين والأجهزة في لوحة Tuya قبل اعتماد النسخة على الجوال.

المراجع: [دمج Android](https://developer.tuya.com/en/docs/app-development/integrated?id=Kceugmu4quhwm)، [الشهادة وSHA-256](https://developer.tuya.com/en/docs/app-development/iot_app_sdk_core_sha1?id=Kao7c7b139vrh).

لم يُعدل حساب Tuya أو ملف إعداد الأصل أو قاعدة الأصل. بعد المعاينة المقيّدة نُقلت إعدادات Tuya إلى ربط دكتور بايك المشفر فقط، مع ثلاثة تعيينات UID مشتقة للحسابات الموجودة في قاعدة المنصة المستقلة. لم تُظهر الأسرار أو تُستدعَ أجهزة، ولم تنسخ APP_KEY الأصلية إلى إعداد المنصة. احتُفظ بنسخة خاصة من الربط السابق قبل التغيير.

## نتيجة قراءة لوحة Tuya — 3 ديسمبر 2026

تمت قراءة صفحة SDK للتطبيق Doctor Bike ومعاينة App overview دون حفظ تعديلات. Package Name for Android هو `com.application.doctorbike` وApp Scheme هو `applicationdoctorbike`. اسم الحزمة غير ظاهر كحقل قابل للتعديل في المعاينة؛ حقلا الاسم فقط قابلان للكتابة. لا إثبات وجود خيار لإضافة حزمة ثانية إلى تعريف SDK نفسه.

صفحة Get Key تعرض ثلاث بصمات SHA256، بينها بصمة نسخة DRB المعاينة83 المذكورة أعلاه. لا حاجة لإضافة البصمة نفسها مرة أخرى، ولا تعني إضافتها أن حزمة DRB المختلفة مقبولة. لم تضغط Show لعرض AppSecret، ولم تنسخ أسرارًا أو تبنِ SDK جديدًا أو تشترك بخدمة.

الصفحة تعرض Development Edition بحد100 مستخدم وتنبيهًا بأنها ليست للإطلاق التجاري أو متاجر التطبيقات. هذا قيد خدمة Tuya نفسها؛ لا يصف حسابات المنصة أو باقي وظائف DRB.

المصدر الرسمي يوضح أن [تعديل اسم الحزمة يحتاج طلب دعم ومراجعة](https://support.tuya.com/en/help/_detail/K95nzzv00y5i1)، وأن [App Schema يحدد نطاق مستخدمي التطبيق](https://support.tuya.com/en/help/_detail/K9g77z3px37yj). لذلك لا تُطلب إعادة تسمية التطبيق الأصلي، ولا يُنشأ تعريف جديد ثم يُفترض أن أجهزته ستنتقل تلقائيًا.

مسودة استفسار للمراجعة فقط، لم تُرسل إلى Tuya:

> We need our new Android app DRB (`com.retailplatform.admin`) to access the existing users, homes, devices, and scenes of our SDK app Doctor Bike (`com.application.doctorbike`, schema `applicationdoctorbike`). The original app must continue working unchanged. Does Tuya support an additional Android package under the same SDK account namespace, or a supported account-system association for a second SDK app? Please specify any required SDK security package, certificate registration, and licensing steps. We are not requesting a rename, deletion, device reset, or migration that disables the original app.

لم يُرسل طلب الدعم؛ يلزم جواب المزود عن المسار المدعوم قبل أي إنشاء صلاحيات أو تعديل تعريفات تمس نطاق الأجهزة.
