# جرد مطابقة متجر Doctor Bike — المرحلة 8ب

> نتيجة24 نوفمبر: اكتمل التنفيذ المحلي واختباراته وفق [بوابة QA المحلية](PHASE8_LOCAL_QA_REPORT_AR.md) و[القائمة الحية](PHASE8_COMPLETION_TASKS_AR.md). الجداول أدناه لقطات تاريخية؛ الجهاز وHTTPS والبناء المحدث بوابات منفصلة.

> تحديث بعد الجرد: ربطت قراءة وتركيب أقسام الرئيسية الأصلية في [تقرير الرئيسية](PHASE8B_HOME_REPORT_AR.md). المصفوفة أدناه لقطة ما قبل تلك الدفعة؛ popup/التفاعلات والهيدر والمنتج الكامل ما زالت مفتوحة.

> تحديث المنتج: [صفحة الأصل ومعرض الصور والخيارات والأفعال](PHASE8B_PRODUCT_REPORT_AR.md) موصولة محليًا. الفيديو والتقييمات والمنتجات المشابهة وBuyNow ما زالت مفتوحة؛ حالات المصفوفة أدناه تاريخية قبل دفعتَي Home/Product.

> تحديث23 نوفمبر: [G06 المنتجات المشابهة](PHASE8B_RELATED_REPORT_AR.md) ربطت محليًا بنفس المكوّن؛ المصفوفة أدناه تاريخية قبل دفعات Home/Product/Related. التقييمات وبقية المطابقة ما زالت مفتوحة.

> تحديث التقييمات23 نوفمبر: [G05](PHASE8B_REVIEWS_REPORT_AR.md) موصول محليًا عبر العرض والنموذج الأصليين وعقود معزولة للقراءة والكتابة. المصفوفة تاريخية قبل Home/Product/Related/Reviews؛ التالي G03، وبقية المطابقة والبوابات مفتوحة.

التاريخ: 22 نوفمبر 2026. **النتيجة: المطابقة الكاملة غير مكتملة، والمرحلة8 مفتوحة.** المصدر الجديد حافظ على مكونات التصميم والسبلاش، لكن مدخل الكتالوج الجديد لم يكن يعيد تركيب الرئيسية والتنقل وصفحة المنتج الأصلية. وجود الملفات القديمة في النسخة الجديدة لا يثبت أنها تعمل عبر `lib/store_build/catalog_main.dart`.

هذه مراجعة مصدر وعقود ومسارات، وليست تجربة هاتف أو مقارنة صور للتطبيق كاملًا. راجعت نسخة المتجر الأصلية `C:/flutter_projects/doctorbike_store` عند `bca71c6` والباكند الأصلي `C:/laragon/www/doctor-bike` عند `ab799fa` بالقراءة فقط. خط الأساس الجديد قبل هذه الدفعة: Store `ad862dd` وBackend `3092b08`. لا بيانات تشغيل أو اتصالات خادم أو SQL أو تعديل للمشاريع الأصلية.

## طريقة الحكم

- «منفذ محليًا» يعني عقدًا/منطقًا/Widgets ضمن التقارير المحددة؛ لا يعني تفعيلًا أو نشرًا.
- «جزئي» يعني أن الجزء الجديد يعمل لكن سلوكًا أو تركيبًا أصليًا ما زال ناقصًا.
- «غير موصول» يعني غياب الطريق من مدخل المنصة الجديد، حتى لو بقي كود Legacy في المستودع.
- «مدخل غير مثبت» يميز route مسجلًا بلا caller مثبت؛ لا يساويه تلقائيًا بميزة أصلية متاحة للمستخدم.
- «غير متاح بالأصل» يمنع اختراع خسارة: البطاقات الرقمية و3D التفاعلي الكامل غير مثبتين كوظيفتين عاملتين في المصادر المفحوصة.

## التغيير المنفذ مع المراجعة

أعيد استعمال `StoreBottomNavigation` الأصلي دون تغييره، بخمس وجهات: الرئيسية والأقسام والطلبات والدعم والحساب. يربط `navigation_shell.dart` الصفحات بالخدمات المقيدة بالمحل والجلسة نفسها؛ الوجهات الخاصة تنشأ عند طلبها، ويطلب الضيف الدخول قبل الطلبات/الدعم. الخروج أو عدم أهلية المصدر يزيل الصفحات الخاصة، والدخول من تبويب الحساب لا يغلق الهيكل. تنقل الأقسام الحالي شبكة مسطحة من `StoreCategoryCard` الأصلي، بلا هرمية أو صور أقسام. هذا تقدم في G01، وليس استعادة كاملة للرئيسية أو الملف الشخصي أو تركيب الهيدر.

## مصفوفة السطح والسلوك

مسارات Flutter أدناه نسبية إلى `lib/` في المتجر الأصلي؛ عمود المنصة يصف المسار الجديد الفعلي. تفاصيل التنفيذ المتبقية في [قائمة العمل](PHASE8_PARITY_WORKLIST_AR.md).

| ID | الأصل ودليل المصدر | حالة المنصة والفجوة | الحد المطلوب |
| --- | --- | --- | --- |
| G01 | `features/home_screen/home_screen.dart`: هيدر، IndexedStack وخمس وجهات | جزئي: أعيد شريط التنقل بهذه الدفعة؛ الهيدر وتركيب الحساب/الصفحات لا يزالان مختلفين | 8: تركيب الواجهة الأصلية عبر adapters، دون Legacy global clients |
| G02 | `features/home_screen/home_page.dart` و`repository/home/home_repository.dart`: hero وأقسام وإعلانات وحملات popup وتفاعلها | غير موصول: reader يعرض بحثًا/شبكة فقط؛ لا عقد Home/banner/popup جديد | 8: Home DTO معزول ثم تركيب الأصل وحملاته |
| G03 | شاشة الأقسام/subcategory وFilterPage وطلب catalog | جزئي: بحث/صفحات/category مسطح؛ DTO يهمل parent_id وصور الأقسام، لا شاشة filter/sort. باكند catalog الموروث يدعم minPrice/maxPrice/availableOnly/onSale/sort بالفعل | 8: تمرير الفلاتر والعقود/الهرمية والصور والتحقق منها |
| G04 | `features/product/product_details_screen.dart` و`features/product/widget/view_image_and_video.dart`: صفحة كاملة، معرض وصورة مكبرة وفيديو | جزئي: `storefront/product_sheet.dart` نافذة نصية ومتغيرات، بلا معرض/فيديو. `PublicStoreProduct` وmedia يقبلان صور raster عامة مقيدة فقط | 8: صفحة الأصل ومعرض آمن؛ الفيديو يحتاج عقد/نقل آمن. 3D بالأصل preview ورسالة عدم توفر viewer كامل، فلا يدعى فقد محرك3D |
| G05 | صفحة المنتج تفتح مراجعات الزبائن | غير موصول: لا DTO/قراءة/كتابة مراجعات عبر المنصة | 8: سطح المراجعات وملكية الكاتب والمنتج |
| G06 | صفحة المنتج تعرض SimilarItemsSection | غير موصول | 8: منتجات مرتبطة مرئية من المحل نفسه |
| G07 | `controller/shop/shop_controller.dart`: buyNow بمسودة مستقلة عن السلة المحفوظة | غير موصول: checkout الحالي لسلة الخادم | 8: شراء مباشر لا يمس السلة مع quote/replay |
| G08 | صفحة المنتج تستعمل SharePlus مع الاسم/الموديل/السعر والرابط | جزئي: رابط معزول ونسخ Clipboard، بلا واجهة المشاركة الأصلية | 8: مشاركة نظام التشغيل مع canonical link للمحل |
| G09 | شاشات الدخول/التسجيل/الاستعادة وStoreAuthController | دخول/تسجيل واستعادة محلية منفذة؛ إرسال الاستعادة غير موصول. الأصل يتحقق من email، رغم عبارة البريد/الهاتف في الواجهة | 8: حفظ UX البريد. 9: sender/worker وإثبات التوصيل؛ لا اختراع phone-login regression |
| G10 | سلة ومفضلة الزبون | منفذتان محليًا مع server validation وتنظيف الجلسة؛ لا يثبت ذلك وضع الضيف | 8: استمرار حمايات الحساب/المحل أثناء إعادة تركيب الأصل |
| G11 | `core/functions/store_cart_storage.dart` وShopController.addToCart: سلة ضيف محفوظة محليًا ومتاحة دون دخول | غير موصول: CustomerCollections يرفض الضيف ولا disk snapshot/legacy merge | 8: مسودة ضيف مرتبطة بالمحل، واستعادة/دمج بعد الدخول بإعادة تحقق؛ لا نسخ بيانات Doctor Bike القديمة هنا |
| G12 | `features/acount/profile_screen.dart` والبيانات الشخصية ورفع `/Users/ProfileImage` | جزئي: معلومات نصية، بلا صورة/رفع أو قائمة الحساب الأصلية. StorefrontAccess يرفض الملفات | 8: قائمة الأصل ورفع/قراءة avatar مقيدين بمالك ومحل وحدود نوع/حجم |
| G13 | عناوين Shiply، مدينة/قرية وتسعير شحن سلطوي | جزئي: عناوين داخلية City محفوظة؛ legacy Shiply غير قابل للطلب حاليًا | 8: العقد والاختيار/المراجعة؛ 9: التوصيل والاعتمادات الفعلية |
| G14 | checkout الأصلي متدرج، عنوان/توصيل/مراجعة وكوبون وCOD | جزئي: core نقدي/quote/حجز/replay وكوبون منفذ؛ ترتيب الخطوات مختلف | 8: إعادة تركيب الخطوات دون فقد حمايات الطلب أو السعر |
| G15 | `core/model/orders_model.dart` وشاشات الطلبات: تبويبات ومتابعة شحنة/رقم تتبع وأحداث Shiply | جزئي: قائمة وصفحات وتفاصيل وstatus logs؛ بلا tabs/filter أو tracking DTO/UI | 8: عرض المتابعة وعقدها؛ 9: تحديث الناقل الفعلي. status logs ليست تتبع ناقل |
| G16 | إلغاء الطلب الأصلي ضمن الحالات المتاحة وخدمة أعمال قد تؤثر ماليًا | جزئي: قبل التسليم للحالات unconfirmed/confirmed/ready/postponed النقدية دون آثار مالية/شحنة/دين/مرتجع فقط | 8: توثيق الفروق وحسم/تنفيذ الحالات الأخرى بأمان؛ لا فتح عمليات مالية إدارية للزبون |
| G17 | support inbox/thread/text/read وmultipart وtyping/presence/realtime | جزئي: نص وتحديث يدوي وعناصر الرسائل الأصلية؛ بلا مرفقات أو قناة حية أو إدارة دعم تشغيلية | 8: ملكية/عقود/واجهة الملفات؛ 9: قنوات الموظف وrealtime وتشغيل التخزين/الإشعارات |
| G18 | `features/notification/notification_screen.dart` وHomeRepository: GetNotifications/EditNotification، مع initializePush مستقل | غير موصول: صندوق الإشعارات/العداد/read API/UI غائب | 8: inbox/read وعزل المستلم؛ 9: FCM. غياب Push لا يؤجل صندوق الإشعارات كله |
| G19 | LangScreen وSettingsScreen: لغة وثيم محفوظان | غير موصول: CatalogApp ثابت ar/light، مع ترجمات موجودة دون اختيار/حفظ | 8: الاختيارات الأصلية وRTL/LTR وتسمية المنتج/المتغير بحسب اللغة |
| G20 | HelpSupportScreen/ContactUs/AboutUs/TermsConditions | غير موصول: الدعم النصي لا يعوض الصفحات والروابط وبيانات التواصل | 8: محتوى وروابط خاصة بالمحل؛ لا توزيع نص Doctor Bike القانوني/التعريفي على الجميع |
| G21 | AccountActionsScreen → AuthRepository.deleteUserAccount → `/Users/BlockUserAndNotActive` | غير موصول: يوجد خروج فقط. عقد الأصل يحظر الحساب، لا يمحو السجلات المالية | 8: تعطيل ذاتي مقيد وقطع الجلسات مع حفظ السجل |
| G22 | changePasswordScreen مسجل وله controller/API `/Auth/ChangePassword` | مدخل غير مثبت: لم يجد البحث caller للـroute خارج route_helper؛ الجديد لا يوصله | قرار نطاق/إتاحة موثق أولًا؛ منفصل عن OTP recovery، ولا يسجل كمكتمل أو مستبعد تلقائيًا |
| G23 | `controller/check_account/account_service.dart`: StartupDecisionPolicy للتحديث/المغلق/offline/أول تشغيل | جزئي: أصل السبلاش محفوظ وfail-closed عام، لكن _CatalogStartup ينتقل إلى guestHome بعد open بلا سياسة التحديث/onboarding الأصلية | 8: adapters لقرارات البدء الأصلية، دون تغيير سبلاش Doctor Bike |
| G24 | checkout يعرض retail/seller عند availableRoles>1 | غير منقول: الطلب الجديد customer retail فقط؛ لا يعني منع كل مستخدم له ارتباط seller من الدخول | 8: تحديد أثر الزبون ذي الصفتين ثم عقد/تسعير وصلاحية صريحة؛ لا استبعاد ضمني بحجة تأجيل المطاعم |
| G25 | `features/acount/payment_methods_screen.dart`: نقدي ورسالة عدم توفر البطاقات الرقمية | صفحة معلومات غير موصولة؛ COD الحالي يعمل محليًا. لا دليل على بوابة بطاقات/حفظ بطاقة قديمة عاملة | 8: وصل معلومة الدفع الصادقة؛ لا اختراع ترحيل gateway غير موجود |

## تغطية routes الأصلية

أحصي **36 تعريف GetPage** من `core/helper/route_helper.dart`، وجرى ربط كل تعريف بمجال أدناه. هذا عدد routes، وليس عدد الميزات الناقصة؛ ميزات كثيرة داخل الصفحة ولا تمتلك route مستقلة. ثابت `categoreyPage` غير مسجل كـGetPage، فلا يضاف للعدد. وجود التسجيل وحده لا يثبت وجود مدخل ظاهر للمستخدم، وG22 يوضح الاستثناء المكتشف.

| route ID الأصلي | مجال المقارنة |
| --- | --- |
| initial | G23 |
| searchScreen | G03 |
| lang | G19 |
| onBoardin | G23 |
| intoLog | G09 |
| signIn | G09 |
| signUp | G09 |
| forgotPassword | G09 |
| storeUnavailable | G23 |
| updateRequired | G23 |
| homePage | G01, G02 |
| checkOutScreen | G14, G24 |
| cartScreen | G10, G11 |
| checkOutDone | G14 |
| notificationScreen | G18 |
| filterPage | G03 |
| profileScreen | G01, G12, G19, G20 |
| personalDetailsPage | G12 |
| changePasswordScreen | G22 |
| termsConditionsPage | G20 |
| aboutUsScreen | G20 |
| categoryScreen | G03 |
| contactUsPage | G20 |
| ordersScreen | G15 |
| orderDetailsScreen | G15, G16 |
| supcategoryScreen | G03 |
| productDetailsScreen | G04, G05, G06, G07, G08 |
| addresses | G13 |
| paymentMethods | G25 |
| settings | G19 |
| helpSupport | G20 |
| accountActions | G21 |
| supportHome | G17 |
| favorites | G10 |
| supportNew | G17 |
| supportConversation | G17 |

## مراجع المقارنة في المصدر الجديد

- المتجر: `lib/storefront/catalog_app.dart`, `navigation_shell.dart`, `storefront_reader.dart`, `product_sheet.dart`, `customer_account_screen.dart`, `customer_collections.dart`, `customer_orders.dart`, `customer_support.dart`, `customer_profile.dart`, `customer_recovery.dart` والشاشات التابعة لها. الدخول عبر `lib/store_build/catalog_main.dart`، وليس HomeScreen القديم.
- الباكند: `routes/platform_api.php` لمسارات المنصة و`routes/api.php` للعقود الموروثة، `app/Services/Storefront/` وخاصة `PublicStoreProduct.php` و`StorefrontAccess.php`، و`app/Http/Controllers/API/Store/StoreItemsController.php` لعقد الفلاتر الموروث. الأصل المقارن: StoreAuthController وStoreUsersController وعقود home/support/notifications/checkout.
- تقارير8ب السابقة تحفظ كأدلة تاريخية لا يعاد تفسيرها كاكتمال للصفحات أو صلاحية إنتاج.

## التحقق وحدوده

أضيفت5 اختبارات Widgets للتنقل بعرضي320/800: طلبات/دعم دون تحميل خاص مبكر، دخول ضيف ثم متابعة وجهته، حساب مضمن لا يغلق الهيكل، مسح مسودة كلمة المرور والصفحات الخاصة، وتعطيل المصدر. اختبارات مدخل الكتالوج الفعلي تتحقق من وجود الشريط الأصلي، وعدلت اختبارات الدخول لتتوقع الحساب داخل تبويبه والخروج إلى الرئيسية. نجحت المجموعة المحددة كاملة:183 Flutter و7 Python، والتحليل دون ملاحظات. تحقق آلي من تطابق مجموعة36 route دون نقص/تكرار ومن أن ملف شريط التنقل الأصلي والجديد متطابقان بالبايت. تفاصيل وحدود الفحص في قائمة العمل.

هذه الاختبارات تثبت السلوك الآلي المحدد، ولا تثبت مطابقة بصرية للتطبيق كاملًا. لم تتغير goldens لتبني الواجهة الجزئية كمرجع جديد. لا بناء/تثبيت جديد أو ADB أو اختبار جهاز أو قاعدة بيانات بهذه الدفعة. آخر baseline Backend سابق:103 اختبارات/35814 assertions في RAM؛ لا حاجة لإعادته لتغيير توثيق فقط. جميع أعلام تشغيل المنصة تبقى معطلة افتراضيًا.
