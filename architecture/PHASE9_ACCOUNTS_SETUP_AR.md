# حسابات المرحلة 9 — Doctor Bike Platform

تحديث27 نوفمبر2026. هذا الملف متابعة تجهيز؛ لا يعني إغلاق المرحلة. ثبت وصول FCM التجريبي للمتجرين والإدارة، وفُحص Pusher فعليًا للمحلين بنفس الحساب مع قنوات وصلاحيات معزولة. **البريد آخر خطوة بعد بقية الشغل بقرار المستخدم.**

## ما تم تجهيزه

- مشروع Firebase الجديد الفعلي: `doctor-bike-platform` باسم Doctor Bike Platform. تم استلام ملف Android وحساب خدمة الخادم من Downloads والتحقق من المشروع والمصادقة دون استخدام مشروع Firebase الأصلي.
- الملف المرفق احتوى `com.drbike.app` و`com.altamayoz.app` و`com.dbplatform.admin`، وهي تختلف عن هوية النسخ المثبتة. أُضيفت التطبيقات المطابقة أدناه إلى نفس المشروع الجديد عبر Firebase Management API، ونُزّلت إعداداتها. التطبيقات التي أنشأها المستخدم بقيت كما هي.
- حُفظت إعدادات Pusher وShiply الأصلية لدكتور بايك خارج Git بالقراءة فقط من ملف إعداداته على الخادم. لم نعدّل الملف أو ندخل قاعدة بياناته أو نغير webhook أو نرسل شحنة.

| التطبيق التجريبي الحالي | Android package | ملف العميل خارج Git |
| --- | --- | --- |
| Doctor Bike Preview، محل A | `com.retailplatform.preview.storea` | `firebase-store-a-google-services.json` |
| التميّز | `com.retailplatform.preview.altamayoz` | `firebase-altamayoz-google-services.json` |
| الإدارة الموحدة | `com.retailplatform.admin` | `firebase-admin-google-services.json` |

هوية التطبيقات المثبتة وأسماء الريبوهات لم تتغير. معرفات الإطلاق التجاري تُراجع عند تجهيز إصدار المتجر، ولا تُبدل داخل JSON يدويًا. iOS مؤجل بقرار المستخدم.

## قرار Shiply وPusher

**متجر دكتور بايك وحسابه في الإدارة الموحدة يستخدمان نفس حساب Shiply الأصلي ونفس Pusher App الأصلي، بقرار المستخدم.** إعداد Shiply يخص Store UUID؛ لا حساب شحن منفصل للزبون وآخر للإدارة. وبناءً على طلب مشاركة Pusher، رُبط التميّز بنفس Pusher App صراحةً داخل سجله المستقل.

- إعداد دكتور بايك ليس إعدادًا افتراضيًا لبقية المحلات. مشاركة Pusher الحالية تخص المحلين التجريبيين فقط؛ Shiply التميّز لم يُجهز.
- قنوات Pusher الجديدة خاصة، تبدأ `private-rp-v1-` ثم البيئة والمحل ونوع الحساب وبصمة الجلسة؛ لا نستخدم قنوات الأصل. secret للخادم وحده.
- أثناء الفحص نستخدم وضع Shiply التجريبي بعد استكمال adapter والتوجيه. تجهيز مفتاح live لا يسمح بإنشاء شحنات حقيقية تلقائيًا.
- **لا نعيد تسجيل webhook لحساب الشحن الأصلي الآن**؛ تغيير رابط الحساب قد يوقف تحديثات الأصل. يلزم توجيه الحدث للشحنة والمحل الصحيحين قبل تحويل معتمد.
- ShiplySettings في وضع المنصة يرفض المفتاح العام؛ يحتاج ربطًا صريحًا للمحل والبيئة. مسارات الشحن القديمة خارج قائمة API المدققة إلى أن تكتمل.

## الملفات الخاصة

```text
C:/Users/Hazem/.ssh/doctor-bike-platform-staging/
  firebase-store-a-google-services.json
  firebase-altamayoz-google-services.json
  firebase-admin-google-services.json
  firebase-sender-service-account.json
  doctor-bike-pusher.private.json
  doctor-bike-shiply-test.private.json
  doctor-bike-shiply-live.private.json
```

حساب خدمة الخادم ومفاتيح Pusher وShiply لا تدخل Git أو APK أو public_html. أدوات البناء تقبل ملف عميل Android العام المطابق فقط، وترفض ملف الخادم أو المشروع/package المختلف. تدخل إعدادات العميل العامة في snapshot البناء المعزول على F: فقط. حساب FCM الجديد حُفظ مشفرًا في سجلي المحلين التجريبيين على staging؛ Pusher مفعّل للمحلين بقنوات منفصلة، وShiply لم يُفعّل.

## ما زال مطلوبًا

| الخدمة | الحالة والخطوة التالية |
| --- | --- |
| FCM | نُشر السجل والطابور وسُجلت الأجهزة، ووصلت رسائل فعلية للمتجرين والإدارة؛ التبديل والخروج في الإدارة مفحوصان. بقي ربط أحداث الأعمال والجدولة والفحوص الموسعة. الإرسال العام متوقف، وأوامر QA فقط هي التي أرسلت |
| Pusher | المحلان يستخدمان نفس Pusher App بربط صريح؛ نجح 56 فحص HTTPS/WebSocket للعزل والإرسال، وأربعة فحوص رفض لواجهات وتوكن بالصيغة القديمة. لا تغيير لقنوات الأصل. إشعار Android عند رسالة الزبون بالخلفية ما زال يحتاج ربط FCM بأحداث الأعمال |
| Shiply | بيانات دكتور بايك محفوظة؛ adapter وتوجيه webhook وفحص Sandbox ما زالت مطلوبة، بدون شحنات حقيقية |
| البريد | **آخر خطوة**. اقتراح `platform@dr-bike.shop` إن كان متاحًا ضمن الخطة. لم يُنشأ صندوق؛ نحتاج hPanel أو بيانات SMTP وعنوان اختبار يملكه المستخدم |
| WhatsApp / Meta | مؤجلان صراحةً بقرار المستخدم؛ لا ربط الآن |
| Fingerprint / Tuya | بيانات وأجهزة خاصة بكل محل عند تفعيل الخدمة؛ لا نسخ تلقائي لإعدادات دكتور بايك |

إنشاء صندوق Hostinger من hPanel → Emails → Mailboxes؛ وصول SSH وحده لا ينشئ جلسة hPanel. أي شراء أو تغيير DNS يُعرض كتغيير محدد قبل تنفيذه. لا ترسل كلمة المرور في الدردشة؛ يكفي ملف خاص ومساره. Hostinger Email تحديدًا ينشر `smtp.hostinger.com` مع SSL على 465؛ Titan أو غيره يعتمد إعداد مزوده.

يمكن فصل الجوال أثناء التطوير؛ نحتاجه بعد تجهيز نشر FCM ونسخ Android. التصميم والسبلاش لا يتغيران بسبب الربط.

## مراجع

- [Firebase Management API](https://firebase.google.com/docs/projects/api/workflow_set-up-and-manage-project)
- [تنظيم المشاريع والبيئات](https://firebase.google.com/docs/projects/dev-workflows/general-best-practices)
- [Android](https://firebase.google.com/docs/android/setup)
- [FCM HTTP v1](https://firebase.google.com/docs/cloud-messaging/send/v1-api)
- [FCM Flutter](https://firebase.google.com/docs/cloud-messaging/flutter/receive-messages)
- [Pusher Channels](https://pusher.com/docs/channels/getting_started/javascript/)
- [صناديق Hostinger](https://www.hostinger.com/support/1583217-how-to-create-and-manage-mailboxes-for-hostinger-email/)
