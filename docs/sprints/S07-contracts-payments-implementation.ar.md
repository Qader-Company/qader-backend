# S07 — توثيق تنفيذ العقود والمدفوعات

تاريخ آخر مراجعة: 3 ديسمبر 2026

المرجع الوظيفي: [S07-contracts-payments-plan.ar.md](./S07-contracts-payments-plan.ar.md)

## 1. ملخص الحالة

يغطي S07 ثلاثة أجزاء مترابطة، وليست موديول الدفع فقط:

1. إعداد أنواع العقود وتثبيت إعداد العقد والعرض داخل طلب التعيين.
2. إنهاء دورة طلب التعيين بعد التوقيع ودفع التعاقد خارج البورتال.
3. دفع الخدمات الرقمية وفتح تقارير التقييم المدفوعة.

الحالة الحالية:

| الجزء | الحالة | الملاحظات |
| --- | --- | --- |
| إدارة أنواع العقود | منفذ | النوعان `managed` و`one_time` وإعداداتهما ورسومهما ومزاياهما وشروطهما |
| تطبيق إعداد العقد على طلب التعيين | منفذ | يحفظ Snapshot مستقلًا عن أي تعديل لاحق في إعداد النوع |
| التوقيع داخل البورتال | غير مطلوب | التوقيع يتم خارجيًا حسب القرار المعتمد |
| دفع التعاقد داخل البورتال | غير مطلوب | يتم خارجيًا بالتنسيق مع العميل |
| إكمال طلب التعيين من الأدمن | منفذ | الأدمن المسؤول يكمل الطلب بعد وصول كل العناصر إلى حالة نهائية |
| Hired Talents | منفذ | قائمة وتفاصيل مشتقة من العناصر المقبولة داخل الطلبات المكتملة |
| Suggested Replacements | منفذ | يعيد حتى 3 بدائل لنفس المسمى بعد رفض عنصر طلب التعيين |
| Cancellation Details | منفذ | يعيد من ألغى العنصر وتاريخ الإلغاء مع سبب الإلغاء الحالي |
| Payment Confirmation وReceipt Upload | ملغيان | دفع التعاقد وتأكيده يتمان خارج البورتال ولا يحفظ إيصال داخل النظام |
| أساس دفع الخدمات الرقمية | منفذ | مستقل عن مزود الدفع ويستخدم ثلاثة جداول فقط |
| ربط التقارير بالدفع | منفذ | Expert Opinion للعميل وتقييما القبول والرفض للموهبة |
| بوابة دفع Production | منفذة برمجيًا | تم تنفيذ Kashier Payment Sessions وWebhook الموقع وReconciliation؛ ينتظر اختبار Sandbox ببيانات Test |

هذا الملف يوثق ما يعمل فعليًا ويحدد الباقي بوضوح؛ لا يعتبر الأجزاء المخططة منفذة.

## 2. القرارات الوظيفية المعتمدة

- التوقيع الحالي يتم خارج البورتال.
- دفع التعاقد المرتبط بطلب التعيين يتم خارج البورتال.
- لا تحفظ نسخة عقد أوإيصال دفع داخل النظام حاليًا.
- لا توجد حالات مستقلة مثل `contract_fully_executed` أو`waiting_to_start` في الـBackend.
- عناصر طلب التعيين تنتهي بنتيجة كل موهبة، بينما الطلب الأب ينتقل لاحقًا إلى `completed` من الأدمن بعد انتهاء الدورة الخارجية.
- الدفع الإلكتروني الحالي مخصص للخدمات الرقمية الثلاث فقط، وليس لراتب الموهبة أودفع التعاقد.
- لا يوجد Refund أوInvoice أوSubscription أوحفظ لوسائل الدفع في النطاق الحالي.

## 3. إدارة أنواع العقود

### 3.1 الأنواع الأساسية

ينشئ `ContractTypeSeeder` النوعين التاليين دون الكتابة فوق إعداد عدله الأدمن سابقًا:

- `managed`: عقد مُدار.
- `one_time`: عمولة لمرة واحدة.

السيدر يضيف البيانات الأساسية والمزايا والشروط عند غيابها فقط، ويبقي النوع غير مفعل حتى يكتمل إعداده.

### 3.2 البيانات المدارة

يدعم نوع العقد:

- الاسم والوصف بالعربية والإنجليزية.
- حالة التفعيل.
- نوع الرسم والقيمة الثابتة والعملة والنسبة.
- Benefits متعددة ومرتبة.
- Terms متعددة ومرتبة.
- Fee overrides حسب المجال المهني وحجم الشركة.
- أيام وساعات العمل الافتراضية.
- Work type وWork mode.
- أيام Hybrid.
- مكان العمل وLatitude وLongitude.

### 3.3 Endpoints الأدمن

```text
GET   /api/v1/admin/contract-types
GET   /api/v1/admin/contract-types/{contractType}
PUT   /api/v1/admin/contract-types/{contractType}
PATCH /api/v1/admin/contract-types/{contractType}/status
```

الصلاحيات المستخدمة:

```text
admin.contract-types.view
admin.contract-types.update
admin.contract-types.toggle-status
```

لا يسمح بتفعيل النوع قبل اكتمال بيانات الرسم والعمل المطلوبة. الأنواع `onsite` و`hybrid` تتطلب بيانات مكان العمل والإحداثيات.

### 3.4 قاعدة البيانات والملفات

Migration:

```text
database/migrations/2026_11_06_000000_create_contract_type_configuration_tables.php
```

الجداول:

- `contract_types`
- `contract_type_benefits`
- `contract_type_terms`
- `contract_type_fee_overrides`

الموديول:

```text
app/Modules/V1/ContractTypes/
database/seeders/ContractTypeSeeder.php
routes/v1/admin/contract-types.php
```

## 4. ربط العقد بطلب التعيين

### 4.1 مصدر الإعدادات عند إنشاء الطلب

عند إرسال طلب تعيين، يستدعي النظام `ContractConfigurationResolver` لكل Talent، ويتحقق من:

- أن نوع العقد مفعل.
- أن راتب الموهبة المتوقع وعملته موجودان.
- أن الراتب المرسل يقع داخل نطاق راتب الموهبة.
- اكتمال إعداد أيام وساعات ونمط العمل.
- صلاحية ساعات البداية والنهاية وإمكانية حساب عدد ساعات العمل.
- اكتمال الرسم الثابت وعملته؛ لأن التدفق الحالي يعتمد الرسم الثابت فقط.
- وجود Fee override مطابق للمجال المهني وحجم الـWorkspace عند توفره، وإلا يستخدم الرسم الافتراضي.

### 4.2 البيانات المثبتة Snapshot

يحفظ `hiring_request_items.contract_configuration_snapshot` نسخة من:

- نوع العقد واسمه ووصفه.
- Benefits وTerms وقت إنشاء الطلب.
- مصدر الرسم: افتراضي أوOverride.
- قيمة الرسم الثابت وعملته.

ويحفظ العرض المرتبط بالعنصر القيم المحسوبة والمثبتة مثل:

- الراتب وعملته.
- Work type وWork mode.
- أيام العمل وبدايتها ونهايتها.
- `hybrid_work_days`.
- `work_hours` المحسوبة من وقت البداية والنهاية.
- `notice_period_days` من ملف الموهبة.
- مكان العمل والإحداثيات.

تغيير إعداد نوع العقد بعد إنشاء طلب التعيين لا يغير الطلب القديم.

### 4.3 ظهور أنواع العقود للعميل

ترجع أنواع العقود المتاحة ضمن بيانات اختيار المواهب قبل إرسال طلب التعيين. `ClientContractTypeResource` يعيد الاسم حسب `Accept-Language` مع الرسم الثابت والإعدادات الافتراضية اللازمة للعرض.

## 5. دورة التعاقد الخارجية

بعد قبول العرض وإكمال المقابلة وقرار العميل:

```text
قبول الموهبة
→ تنسيق Qader خارجيًا
→ توقيع العقد خارج البورتال
→ دفع التعاقد خارج البورتال
→ تأكيد الأدمن اكتمال طلب التعيين
```

لا توجد في التنفيذ الحالي:

- شاشة توقيع إلكتروني.
- رفع عقد موقع.
- رفع أوتوثيق إيصال دفع التعاقد.
- Contract lifecycle أوContract status مستقلة.
- Action منفصلة لتأكيد التوقيع.
- Action منفصلة لتأكيد دفع التعاقد.

### 5.1 إكمال طلب التعيين

الـEndpoint المنفذ:

```text
POST /api/v1/admin/hiring-requests/{hiringRequest}/complete
```

السلوك المنفذ:

- يستخدم `admin.hiring-requests.handle`.
- ينفذه الأدمن المسؤول عن الطلب.
- يشترط أن يكون الطلب `active`.
- يمنع الإكمال إذا وجد Item في `pending`, `offer`, `interview` أو`on_hold`.
- يبقي العناصر النهائية في `accepted`, `rejected` أو`cancelled` دون إنشاء حالات عقد مشتقة.
- يحدث الطلب الأب إلى `completed` داخل Transaction.
- يسجل Event واحدًا باسم `completed` مع أعداد النتائج النهائية.
- لا يستقبل حقول `signed` أو`paid` ولا يرفع مستندات.

### 5.2 Hired Talents

الـEndpoints المنفذة:

```text
GET /api/v1/client/workspaces/{workspace}/hired-talents
GET /api/v1/client/workspaces/{workspace}/hired-talents/{item}
```

مصدر البيانات هو Hiring Request Item دون جدول جديد:

```text
hiring_request.status = completed
AND hiring_request_item.status = accepted
AND hiring_request.workspace_id = current workspace
```

`{item}` هو معرف عنصر طلب التعيين للحفاظ على ارتباط شروط العرض بعملية التعيين الصحيحة. بيانات الاتصال لا تظهر من هذا المسار إلا بعد اكتمال الطلب.

القائمة تدعم البحث والفلاتر بحسب نوع العقد وتاريخ التعاقد والترتيب الأحدث أوالأقدم. التفاصيل تعيد بيانات الاتصال وLinkedIn وبيانات الوظيفة والراتب وشروط العمل، وتحسب `start_date` من وقت قبول آخر عرض مضافًا إليه `notice_period_days`.

### 5.3 Suggested Replacements

الـEndpoint المنفذ:

```text
GET /api/v1/client/workspaces/{workspace}/hiring-request-items/{item}/suggested-replacements
```

- متاح فقط لعنصر حالته `rejected` داخل الـWorkspace الحالية.
- يعيد بحد أقصى ثلاث مواهب مقبولة وفعالة لها نفس المسمى الوظيفي.
- يستبعد الموهبة المرفوضة وأي موهبة موجودة بالفعل في طلب نشط أوPending لنفس الـWorkspace.
- يستخدم بطاقات الـMarketplace المجهولة نفسها، لذلك لا يكشف الاسم أوبيانات الاتصال.

### 5.4 Cancellation Details

أضيف إلى بيانات عنصر طلب التعيين دون تغيير الحقول القديمة:

```json
{
  "cancelled_by": {
    "id": 1,
    "full_name": "Admin Name"
  },
  "cancelled_at": "2026-12-03T10:00:00.000000Z",
  "cancellation_reason": "Reason text"
}
```

تستخرج بيانات الملغي من Event الإلغاء المسجل، ولا يضاف عمود مكرر إلى جدول العناصر.

## 6. الخدمات الرقمية المدفوعة

الخدمات المنفذة:

| الخدمة | المشتري | الهدف | السعر الافتراضي |
| --- | --- | --- | --- |
| `qader_expert_opinion` | عضو Client لديه صلاحية السوق | Talent profile | `250 EGP` |
| `detailed_rejection_feedback` | الموهبة | Talent Application مرفوضة | `100 EGP` |
| `profile_expert_review` | الموهبة | Talent Application مقبولة | `10 USD` |

الدفع يفتح تقريرًا موجودًا بالفعل ولا ينشئ مهمة Review جديدة. يتضمن Detailed Feedback مراجعة الـCV، ويمكن للأدمن تحديد ما إذا كانت الخدمة تتجاوز فترة انتظار إعادة التقديم من Platform Settings. الإعداد مغلق افتراضيًا حفاظًا على السياسة الحالية.

### 6.1 Platform Settings

الأسعار والعملات موجودة في `PaidServicesSettings` ويمكن للأدمن تعديلها عبر إعدادات المنصة:

```text
GET   /api/v1/admin/platform-settings
PATCH /api/v1/admin/platform-settings/paid-services
```

مفاتيح الإعدادات:

```text
qader_expert_opinion_price
qader_expert_opinion_currency
detailed_rejection_feedback_price
detailed_rejection_feedback_currency
detailed_rejection_feedback_skips_reapply_waiting_period
profile_expert_review_price
profile_expert_review_currency
```

السعر والعملة يؤخذان من الإعدادات ويحفظان على Payment وقت بدء العملية؛ لا يستقبلهما النظام من الـFrontend.

## 7. هيكل موديول الدفع

### 7.1 قاعدة البيانات

Migration:

```text
database/migrations/2026_11_25_000000_create_payment_tables.php
```

الجداول الثلاثة فقط:

- `payments`: عملية الشراء والمالك والهدف والخدمة والسعر والحالة.
- `payment_attempts`: محاولة بوابة الدفع وبيانات Checkout غير الحساسة.
- `payment_webhook_events`: أحداث Webhook المشفرة وحالة معالجتها ومنع التكرار.

لا تحفظ أرقام بطاقات أوCVV أوAuthorization headers أوأسرار التوقيع.

### 7.2 ملكية الشراء

#### العميل

- شراء Expert Opinion يتبع `owner_client_id + talent_id`.
- الـWorkspace في المسار هي سياق العضوية والصلاحية فقط.
- المستخدم الذي بدأ العملية يحفظ في `payer_user_id` للتتبع.
- الشراء يفتح التقرير لمالك الحساب وكل عضو لديه صلاحية السوق داخل أي Workspace يملكها نفس المالك.

#### الموهبة

- الشراء يتبع حساب الموهبة في `payer_user_id`.
- الهدف هو `talent_application_id` بعينه.
- الطلب المرفوض يختار `detailed_rejection_feedback` تلقائيًا.
- الطلب المقبول يختار `profile_expert_review` تلقائيًا.
- شراء تقرير محاولة لا يفتح تقارير المحاولات الأخرى.

### 7.3 الحالات

حالات Payment والمحاولة الموحدة:

```text
pending
processing
paid
failed
cancelled
expired
```

فتح التقرير يعتمد على `paid` فقط.

## 8. Endpoints الدفع والتقارير

### 8.1 العميل

```text
POST /api/v1/client/workspaces/{workspace}/talent-marketplace/{talent}/expert-opinion/checkout
GET  /api/v1/client/workspaces/{workspace}/payments/{payment_reference}
GET  /api/v1/client/workspaces/{workspace}/talent-marketplace/{talent}/expert-opinion
```

### 8.2 الموهبة

```text
POST /api/v1/talent/applications/{application}/evaluation/checkout
GET  /api/v1/talent/payments/{payment_reference}
GET  /api/v1/talent/profile/evaluation
```

مسار Checkout يرتبط بالـApplication المحددة، بينما مسار عرض التقرير الحالي يعرض تقييم ملف الموهبة وفق الـApplication التي يحلها الـBackend للمستخدم. لا توجد حاليًا Endpoint عرض مستقلة باسم `applications/{application}/evaluation`.

### 8.3 Webhook

```text
POST /api/v1/webhooks/payments/{provider}
```

مسار Webhook لا يستخدم Bearer Token أو`X-Authorization`. الحماية مسؤولية Adapter المزود عن طريق التوقيع الرسمي، ثم مطابقة المرجع والمبلغ والعملة قبل تسجيل النجاح.

### 8.4 منع تكرار الدفع

- لا يرسل الـFrontend `Idempotency-Key`.
- يولد الـBackend `purchase_key` ثابتة من الخدمة والهدف.
- لكل خدمة وهدف Payment واحدة فقط، ويحميها Unique index في قاعدة البيانات.
- تكرار Checkout أثناء محاولة فعالة يعيد Payment ومحاولة الدفع نفسهما.
- بعد `failed`, `cancelled` أو`expired` تنشأ `payment_attempt` جديدة تحت Payment نفسها.
- `gateway_request_id` يمنع تكرار إنشاء محاولة المزود عند Timeout.
- حدث Webhook المكرر يعيد نجاحًا دون تكرار المعالجة.

## 9. الصلاحيات وفتح التقارير

لا توجد صلاحيات Client منفصلة للدفع أورؤية Expert Opinion. تستخدم الدورة:

```text
client.marketplace.view
```

- الـOwner يمتلكها تلقائيًا.
- منحها لعضو يسمح له بتصفح السوق وبدء الدفع ورؤية المراجعات التي اشتراها حساب المالك.
- لا يستطيع العضو فتح Workspace ليس عضوًا فيها حتى لو كان الشراء مشتركًا تحت المالك نفسه.

الحقول المستخدمة في الواجهات:

- `expert_opinion_is_available`: يكون صحيحًا عند وجود التقرير وPayment ناجحة لنفس المالك والموهبة.
- `evaluation_is_available`: يكون صحيحًا عند وجود التقرير وPayment ناجحة لنفس Talent Application.
- يعيد `GET /api/v1/talent/application` الكائن `evaluation_purchase` قبل بدء Checkout، ويحتوي نوع الخدمة والسعر الحالي والعملة وحالة الشراء.
- `includes_cv_review=true` لخدمة `detailed_rejection_feedback` وفق التصميم؛ المقصود محتوى مراجعة الـCV داخل التقرير وليس إرجاع ملف CV داخل هذا الكائن.
- `skips_reapply_waiting_period` يعكس إعداد `detailed_rejection_feedback_skips_reapply_waiting_period` لخدمة الرفض فقط، والقيمة الافتراضية `false`.
- عند تفعيل الإعداد ونجاح الدفع يصبح `can_reapply=true` للطلب المرفوض غير المحظور، دون تعديل `reapply_at` التاريخي للمحاولة القديمة.
- كل إعادة تقديم تنشئ `Talent Application` جديدة؛ جدول Talent يظل البروفايل، وكل Application تمثل محاولة مستقلة.

نجاح Redirect أوSDK في الـFrontend لا يفتح التقرير؛ المصدر المعتمد هو Webhook موثق أوReconciliation من المزود.

## 10. حماية Webhook ومعالجة الحالات

- `PaymentGatewayInterface` يعزل Business Flow عن المزود.
- Adapter المزود يتحقق من التوقيع قبل تعديل قاعدة البيانات.
- Payload الحدث يحفظ مشفرًا وبعد تنقيته.
- Unique على محاولة الدفع ومعرف الحدث يمنع Replay الداخلي.
- المعالجة تستخدم Queue وDatabase locks.
- لا يسمح لحدث متأخر بإرجاع Payment مدفوعة إلى حالة أقدم.
- يسمح بتأكيد `paid` اللاحق إذا وصل بعد حالة مؤقتة أوفشل قابل للمراجعة.
- `payments:reconcile` يراجع المحاولات المعلقة عند فقد Webhook.
- Scheduler يشغل Reconciliation كل خمس دقائق.
- توجد Rate Limit مستقلة للـWebhook.

## 11. الـAdapters الحالية والمتبقي للإنتاج

`FakePaymentGateway` متاح في `local` و`testing` فقط، ويرفض العمل في Production. وتم تنفيذ `KashierPaymentGateway` ليقدم:

- إنشاء Hosted Payment Session وإرجاع `sessionUrl` في نفس Response الحالية.
- توقيع Webhook الرسمي باستخدام `x-kashier-signature` وPayment API Key.
- تحويل حالات Kashier إلى الحالات الداخلية دون الثقة في Redirect.
- الاستعلام عن Payment Session للمطابقة الاحتياطية.
- عدم تخزين أوإرجاع Secret Key أوPayment API Key.

أي مزود إضافي مستقبلًا يضاف كـAdapter جديد يطبق:

```php
interface PaymentGatewayInterface
{
    public function createCheckout(PaymentAttempt $attempt): CheckoutSessionData;

    public function parseWebhook(Request $request): PaymentWebhookData;

    public function fetchPayment(PaymentAttempt $attempt): GatewayPaymentData;
}
```

لا تحتاج الجداول أوBusiness Flow إلى تغيير عند إضافة المزود. المتبقي لتشغيل Kashier فعليًا:

1. إضافة Merchant ID وPayment API Key وSecret Key الخاصة ببيئة Test.
2. تثبيت Redirect URL مع الـFrontend.
3. تسجيل `POST /api/v1/webhooks/payments/kashier` داخل Kashier Dashboard.
4. تنفيذ Sandbox end-to-end للخدمات الثلاث وEGP وUSD.

## 12. الملفات الأساسية

```text
app/Modules/V1/ContractTypes/
app/Modules/V1/HiringRequests/Application/Services/ContractConfigurationResolver.php
app/Modules/V1/Payments/
app/Console/Commands/ReconcilePendingPaymentsCommand.php
app/Settings/PaidServicesSettings.php
config/payments.php
config/modules.php
routes/v1/admin/contract-types.php
routes/v1/client/payments.php
routes/v1/talent/payments.php
routes/v1/webhooks/payments.php
database/migrations/2026_11_06_000000_create_contract_type_configuration_tables.php
database/migrations/2026_11_25_000000_create_payment_tables.php
database/settings/2026_11_15_000000_create_platform_settings.php
database/seeders/ContractTypeSeeder.php
lang/ar/payments.php
lang/en/payments.php
tests/Feature/PaymentFoundationTest.php
tests/Unit/KashierPaymentGatewayTest.php
tests/Feature/ClientTalentMarketplaceFlowTest.php
tests/Feature/TalentEvaluationReadTest.php
```

## 13. الاختبارات المنفذة

التغطية الحالية تتحقق من:

- منع تكرار Payment من الـBackend عند إعادة Checkout لنفس الخدمة والهدف.
- إنشاء Attempt جديدة بعد فشل المحاولة السابقة دون إنشاء Payment أخرى.
- التحقق من Webhook وتسجيل الدفع الناجح.
- تجاهل Webhook المكرر.
- مشاركة Expert Opinion بين Workspaces التابعة لنفس المالك.
- منع عرض Expert Opinion قبل الدفع.
- منع عرض تقييم الموهبة قبل الدفع.
- فتح التقرير الصحيح بعد Payment ناجحة.
- استقلال شراء Talent Application عن المحاولات الأخرى.

آخر تشغيل مركز لتكامل الدفع:

```text
15 tests passed
66 assertions
```

## 14. أوامر التطبيق عبر Docker

```bash
docker compose -f compose.yaml -f compose.local.yaml exec app php artisan migrate
docker compose -f compose.yaml -f compose.local.yaml exec app php artisan db:seed --class=ContractTypeSeeder --force
docker compose -f compose.yaml -f compose.local.yaml exec app php artisan optimize:clear
docker compose -f compose.yaml -f compose.local.yaml exec app php artisan payments:reconcile
docker compose -f compose.yaml -f compose.local.yaml exec app php artisan scribe:generate
```

يجب تشغيل Queue Worker وLaravel Scheduler في بيئة التشغيل لمعالجة Webhooks وReconciliation.

إعداد Local/Testing:

```env
PAYMENT_GATEWAY=fake
PAYMENT_FAKE_WEBHOOK_SECRET=change-this-local-secret
PAYMENT_WEBHOOK_RATE_LIMIT=120
```

إعداد Kashier Test/Live موثق بالكامل في `S07-kashier-payment-integration-plan.ar.md`. في Production لا يضبط `PAYMENT_GATEWAY=fake`.

## 15. المتبقي لإغلاق S07 كاملًا

1. توفير بيانات Kashier Test وتنفيذ سيناريوهات Sandbox الفعلية.
2. تثبيت Redirect URL وتسجيل Webhook URL في Dashboard.
3. إعادة توليد OpenAPI واستيراده في Apidog بعد تثبيت الإعدادات التشغيلية.

لا يدخل ضمن المتبقي توقيع إلكتروني أوPayment Confirmation أوReceipt Upload أوحفظ عقد أوإيصال دفع التعاقد؛ هذه الأجزاء ملغاة من التدفق الحالي بقرار صريح.
