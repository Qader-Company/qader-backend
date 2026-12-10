# S07 — خطة تكامل بوابة Kashier

الحالة: **تم تنفيذ التكامل البرمجي، وينتظر بيانات Kashier Test واختبار Sandbox الفعلي**  
تاريخ آخر تحديث: 7 ديسمبر 2026  
المزود المعتمد: [Kashier](https://www.kashier.io/)  
المرجع الوظيفي: [S07-contracts-payments-plan.ar.md](./S07-contracts-payments-plan.ar.md)  
مرجع التنفيذ الحالي: [S07-contracts-payments-implementation.ar.md](./S07-contracts-payments-implementation.ar.md)

## 1. الهدف

ربط موديول الدفع المحايد للمزود الموجود حاليًا مع Kashier، دون تغيير دورة الخدمات المدفوعة أوإضافة جداول جديدة.

الخدمات التي ستدفع عبر Kashier هي:

1. `qader_expert_opinion` للعميل.
2. `detailed_rejection_feedback` للموهبة المرفوضة.
3. `profile_expert_review` للموهبة المقبولة.

دفع التعاقد ورواتب المواهب يظلان خارج البورتال، ولا يدخلان في تكامل Kashier الحالي.

## 2. الموجود حاليًا ولن يعاد بناؤه

المشروع يحتوي بالفعل على:

- `PaymentGatewayInterface` لفصل البيزنس عن مزود الدفع.
- `PaymentGatewayManager` لاختيار المزود من الإعدادات.
- `FakePaymentGateway` للاختبارات المحلية.
- خدمات إنشاء Checkout ومعالجة Webhook ومطابقة المدفوعات المعلقة.
- حماية من تكرار الشراء من خلال `purchase_key` الذي يولده الـBackend.
- الجداول الثلاثة:
  - `payments`.
  - `payment_attempts`.
  - `payment_webhook_events`.
- Endpoints إنشاء Checkout والاستعلام عن حالة الدفع للعميل والموهبة.
- Webhook عام بالمزود:

```text
POST /api/v1/webhooks/payments/{provider}
```

وبعد تنفيذ الخطة سيستخدم Kashier المسار:

```text
POST /api/v1/webhooks/payments/kashier
```

لا تتطلب الخطة Migration جديدة ولا تغيير شكل Responses الحالية.

## 3. أسلوب التكامل

سيستخدم النظام **Kashier Payment Sessions** بدل Direct API:

1. الـBackend ينشئ Payment Session لدى Kashier.
2. Kashier يعيد `sessionUrl`.
3. الـBackend يعيد الرابط للـFrontend في `checkout.checkout_url` الموجود حاليًا.
4. المستخدم ينتقل إلى Hosted Checkout الخاصة بـKashier.
5. Kashier يعيد المستخدم إلى رابط الـFrontend بعد انتهاء المحاولة.
6. النظام لا يفتح الخدمة اعتمادًا على Redirect أو`paymentSuccess` من المتصفح.
7. يثبت نجاح الدفع عن طريق Webhook موقع من Kashier، مع استخدام Verify API للمطابقة الاحتياطية.

اختيار Payment Sessions يقلل نطاق PCI DSS؛ لأن النظام لا يستقبل أويسجل أرقام البطاقات أوCVV. توثيق Kashier يسمح باستخدام `sessionUrl` كـRedirect أوداخل iframe، لكن الخطة الحالية تقترح Redirect لأنه الأبسط ولا يحتاج Checkout UI داخل المشروع.

المراجع الرسمية:

- [Kashier Payment Sessions](https://developers.kashier.io/docs/accept-payments/payment-sessions)
- [Kashier Webhooks](https://developers.kashier.io/docs/webhooks)
- [Kashier API Keys](https://developers.kashier.io/docs/get-started/api-keys)

## 4. إنشاء Payment Session

### 4.1 الطلب إلى Kashier

بيئة Test:

```text
POST https://test-api.kashier.io/v3/payment/sessions
```

بيئة Live:

```text
POST https://api.kashier.io/v3/payment/sessions
```

Headers:

```text
Authorization: {KASHIER_SECRET_KEY}
api-key: {KASHIER_PAYMENT_API_KEY}
Content-Type: application/json
```

قيمة `Authorization` هي الـSecret Key مباشرة دون `Bearer`.

### 4.2 ربط حقول المشروع بحقول Kashier

| المشروع | Kashier | الملاحظة |
| --- | --- | --- |
| `payment_attempts.gateway_request_id` | `order` | معرف فريد لكل محاولة دفع |
| `payments.amount` | `amount` | يرسل كقيمة عشرية بالعملة الأساسية، مثل `100.00` |
| `payments.currency` | `currency` | `EGP` أو`USD` حسب الخدمة |
| `payments.reference` | `metaData.payment_reference` | للتتبع فقط، ولا يعتمد عليه لإثبات النجاح |
| `payments.service` | `description` و`metaData.service` | الوصف أقل من 120 حرفًا |
| `payments.payer_user_id` | `customer.reference` | معرف داخلي لا يحتوي بيانات حساسة |
| بريد المستخدم | `customer.email` | يقرأ من صاحب عملية الدفع |
| Locale الحالي | `display` | `ar` أو`en` |
| Kashier `_id` | `payment_attempts.provider_reference` | معرف Session لدى Kashier |
| Kashier `sessionUrl` | `payment_attempts.checkout_url` | يعاد للـFrontend |
| Kashier `expireAt` | `payment_attempts.expires_at` | وقت انتهاء Session |

الحقول الأساسية المقترحة للطلب:

```json
{
  "expireAt": "ISO-8601 future timestamp",
  "maxFailureAttempts": 3,
  "paymentType": "credit",
  "amount": "100.00",
  "currency": "EGP",
  "order": "payment-attempt-gateway-request-id",
  "merchantRedirect": "frontend payment result URL",
  "display": "ar",
  "type": "one-time",
  "allowedMethods": "card,wallet",
  "merchantId": "MID-XXXX-XXXX",
  "failureRedirect": false,
  "manualCapture": false,
  "enable3DS": true,
  "customer": {
    "email": "payer@example.com",
    "reference": "1"
  },
  "metaData": {
    "payment_reference": "internal-payment-reference",
    "service": "detailed_rejection_feedback"
  }
}
```

لا ترسل أسرار النظام أوبيانات بطاقة أوCVV داخل `metaData` أو`provider_data` أوLogs.

### 4.3 نتيجة إنشاء الجلسة

يعيد `KashierPaymentGateway::createCheckout()` البيانات الموحدة التالية:

```text
mode              = redirect
providerReference = Kashier session _id
checkoutUrl        = Kashier sessionUrl
expiresAt          = Kashier expireAt
publicConfig       = provider فقط عند الحاجة
providerData       = بيانات تشغيلية غير حساسة فقط
```

وبذلك يظل Response الحالي للـFrontend كما هو:

```json
{
  "payment": {
    "reference": "...",
    "service": "detailed_rejection_feedback",
    "amount": "100.0000",
    "currency": "EGP",
    "status": "processing"
  },
  "checkout": {
    "mode": "redirect",
    "checkout_url": "https://payments.kashier.io/session/...",
    "client_token": null,
    "public_config": {
      "provider": "kashier"
    },
    "expires_at": "2026-12-03T12:30:00+00:00"
  }
}
```

## 5. Webhook والأمان

### 5.1 استقبال الحدث

المسار عام لأن Kashier يستدعيه Server-to-Server، لذلك لا يستخدم Bearer Token أو`X-Authorization`، مع إبقاء Rate Limit الموجود:

```text
POST /api/v1/webhooks/payments/kashier
```

### 5.2 التحقق من التوقيع

ينفذ `KashierPaymentGateway::parseWebhook()` الخطوات الرسمية التالية:

1. التأكد من وجود `data` و`data.signatureKeys` وHeader باسم `x-kashier-signature`.
2. ترتيب `signatureKeys` أبجديًا.
3. عدم الوثوق إلا بالحقول الموجودة داخل `signatureKeys`.
4. أخذ قيم الحقول من `data` وترميز كل قيمة منفردة وفق RFC 3986.
5. إنشاء Query String بصيغة `key=value&key=value`.
6. حساب HMAC-SHA256 باستخدام **Payment API Key**، وليس Secret Key.
7. المقارنة باستخدام `hash_equals`.
8. رفض الطلب قبل أي كتابة في قاعدة البيانات إذا كان التوقيع غير صحيح.

الحقول التي يعتمد عليها النظام يجب أن تكون ضمن `signatureKeys`:

```text
status
amount
currency
merchantOrderId
transactionId
```

بعد نجاح التوقيع، يقارن النظام:

- `merchantOrderId` مع `payment_attempts.gateway_request_id`.
- المبلغ مع `payments.amount` بعد تحويله إلى Minor Units.
- العملة مع `payments.currency`.

لن تفتح الخدمة إذا اختلف المبلغ أوالعملة أوتعذر العثور على محاولة الدفع.

### 5.3 منع التكرار

Kashier قد يرسل الحدث أكثر من مرة. يستخدم النظام:

```text
event_id = transactionId + ":" + status
```

مع الـUnique Constraint الموجود على:

```text
payment_attempt_id + event_id
```

وبذلك لا يؤدي تكرار Webhook إلى فتح الخدمة أومعالجة الدفع مرتين. توصي Kashier باستخدام `transactionId + status` كمفتاح Idempotency للـWebhook.

### 5.4 الاستجابة

- يعاد HTTP `200` بسرعة بعد التحقق والتسجيل.
- تتم المعالجة الفعلية من خلال Queue الموجودة.
- الحدث المكرر يمكن تأكيده بـ`200` دون إعادة تنفيذ أثر الدفع.
- لا تسجل Headers الحساسة أومفاتيح Kashier في Logs.

## 6. تحويل حالات Kashier

لا يعتبر `event = pay` دليل نجاح؛ القرار يعتمد على `data.status`:

| Kashier | النظام | السلوك |
| --- | --- | --- |
| `SUCCESS` | `paid` | تثبيت `paid_at` وفتح الخدمة |
| `PENDING` | `processing` | انتظار Webhook آخر أوReconciliation |
| `FAILURE` | `failed` | إنهاء المحاولة والسماح بمحاولة جديدة لاحقًا |

يسجل `event` و`transactionResponseCode` والبيانات غير الحساسة داخل `provider_data` لأغراض الدعم الفني، لكن لا يستخدم `event` منفردًا لتحديد نجاح الدفع.

## 7. المطابقة الاحتياطية Reconciliation

يطبق `KashierPaymentGateway::fetchPayment()` على المحاولات `pending` و`processing` باستخدام Session ID المحفوظ:

بيئة Test:

```text
GET https://test-api.kashier.io/v3/payment/sessions/{sessionId}/payment
```

بيئة Live:

```text
GET https://api.kashier.io/v3/payment/sessions/{sessionId}/payment
```

Header:

```text
Authorization: {KASHIER_SECRET_KEY}
```

يستمر الأمر الموجود حاليًا دون تغيير واجهته:

```bash
php artisan payments:reconcile --limit=100
```

الـReconciliation ليس بديلًا عن Webhook، بل مسار احتياطي عند تأخره أوفقدانه. النتائج غير الحاسمة لا تحول الدفع إلى `failed` ولا تسمح بإنشاء Charge جديد تلقائيًا.

## 8. إعدادات البيئة

تضاف الإعدادات التالية إلى `config/payments.php` وملفات `.env.example` فقط، ولا ترفع القيم الحقيقية إلى Git:

```dotenv
PAYMENT_GATEWAY=kashier

KASHIER_MODE=test
KASHIER_MERCHANT_ID=
KASHIER_PAYMENT_API_KEY=
KASHIER_SECRET_KEY=
KASHIER_REDIRECT_URL="https://qader-frontend.vercel.app/ar/payments/return?reference={reference}"
KASHIER_ALLOWED_METHODS=card,wallet
KASHIER_SESSION_TTL_MINUTES=30
KASHIER_MAX_FAILURE_ATTEMPTS=3
KASHIER_CONNECT_TIMEOUT_SECONDS=5
KASHIER_TIMEOUT_SECONDS=15
```

يستبدل `KashierPaymentGateway` الجزء `{reference}` بقيمة `payments.reference` الخاصة بعملية الدفع قبل إرسال `merchantRedirect` إلى Kashier. بعد الرجوع يستعمل الـFrontend هذه القيمة للاستعلام عن حالة العملية من Endpoint الدفع الخاصة بالـPortal.

قواعد الإعداد:

- `test` يستخدم `https://test-api.kashier.io` ومفاتيح Test فقط.
- `live` يستخدم `https://api.kashier.io` ومفاتيح Live فقط.
- يمنع تشغيل `KASHIER_MODE=test` في Production إذا كانت السياسة التشغيلية تتطلب مدفوعات حقيقية.
- يمنع إنشاء Checkout عند غياب MID أوأي مفتاح مطلوب أوRedirect URL.
- الـSecret Key وPayment API Key لا يظهران في Responses أوLogs أوScribe.
- بعد تعديل Environment على السيرفر يشغل `php artisan optimize:clear`.

## 9. الملفات المنفذة

### 9.1 ملفات جديدة

```text
app/Modules/V1/Payments/Infrastructure/Gateways/KashierPaymentGateway.php
app/Modules/V1/Payments/Infrastructure/Gateways/KashierWebhookSignatureVerifier.php
tests/Unit/KashierPaymentGatewayTest.php
```

تم فصل Signature Verifier عن الـGateway، وتغطي اختباراته حالات التوقيع الصحيح والخاطئ وترتيب الحقول ضمن اختبار الـGateway.

### 9.2 ملفات تعدل

```text
config/payments.php
.env.example
.env.docker.example
lang/ar/payments.php
lang/en/payments.php
docs/sprints/S07-contracts-payments-implementation.ar.md
```

وتعدل الخدمات المشتركة فقط إذا احتاج Kashier معلومة لا ينقلها الـContract الحالي؛ لا يضاف كود خاص بـKashier داخل Controllers أوBusiness services.

## 10. عقد الـFrontend

لا تتغير Endpoints إنشاء Checkout أوالاستعلام عن الدفع.

المطلوب من الـFrontend:

1. يستدعي Checkout endpoint الحالي.
2. إذا كان `payment.status = paid` و`checkout = null` ينتقل مباشرة إلى التقرير.
3. إذا كان `checkout.mode = redirect` يفتح `checkout.checkout_url`.
4. بعد عودة المستخدم إلى `KASHIER_REDIRECT_URL` يستعلم عن حالة الدفع من Endpoint الحالية.
5. يعرض حالة انتظار مع `pending` أو`processing`.
6. لا يعتبر Query Parameters في Redirect أوأي Browser event دليل دفع ناجح.
7. يفتح التقرير فقط عندما يعيد Backend الحالة `paid` أويعيد Flag الوصول المسموح.

لا تصل أي مفاتيح Kashier إلى الـFrontend.

## 11. خطة الاختبارات

### 11.1 Unit Tests

- ترتيب `signatureKeys` قبل الحساب.
- RFC 3986 encoding لكل قيمة منفردة.
- قبول Signature صحيحة ورفض Signature خاطئة أوفارغة.
- رفض غياب حقل يعتمد عليه النظام من `signatureKeys`.
- تحويل `SUCCESS`, `PENDING`, `FAILURE` إلى الحالات الداخلية الصحيحة.
- تحويل المبلغ من قيمة Kashier إلى Minor Units لكل من EGP وUSD.

### 11.2 Integration Tests باستخدام `Http::fake()`

- إنشاء Session ناجحة وحفظ `_id`, `sessionUrl`, `expireAt`.
- رفض Response ناقصة من Kashier.
- معالجة 400 و401 و403 و429 و5xx دون تسريب بيانات حساسة.
- معالجة Timeout وConnection failure كفشل مؤقت يمكن إعادة المحاولة بعده.
- Verify API يعيد paid وpending وfailed.
- التأكد أن Base URL والمفاتيح يتغيران بين Test وLive.

### 11.3 Feature Tests

- Checkout العميل يعيد Redirect URL دون تغيير شكل Response.
- Checkout الموهبة يعيد Redirect URL دون تغيير شكل Response.
- Webhook ناجح يفتح الخدمة المطلوبة مرة واحدة.
- Webhook مكرر لا يكرر المعالجة.
- Webhook غير موقع أوبتوقيع خاطئ يرفض.
- اختلاف المبلغ أوالعملة لا يفتح الخدمة.
- `PENDING` لا يفتح الخدمة.
- `FAILURE` يسمح بإنشاء Attempt جديدة مع بقاء Payment نفسها.
- Redirect وحده لا يغير حالة الدفع.
- Fake Gateway يظل يعمل في `local` و`testing` ولا يتأثر.

### 11.4 اختبار Sandbox يدوي

بعد توفير Test credentials:

1. إنشاء Checkout لكل خدمة من الخدمات الثلاث.
2. اختبار Card ناجحة.
3. اختبار Declined وExpired Card وTimeout حسب [بيانات اختبار Kashier](https://developers.kashier.io/docs/get-started/testing).
4. اختبار Wallet إذا كانت مفعلة.
5. إغلاق صفحة الدفع قبل الإكمال والتأكد أن الخدمة لم تفتح.
6. إعادة إرسال Webhook من Dashboard والتأكد من Idempotency.
7. تعطيل Queue مؤقتًا ثم تشغيلها والتأكد من معالجة الحدث المسجل.
8. تشغيل Reconciliation على محاولة لم يصل Webhook الخاص بها.
9. التأكد من خدمة `profile_expert_review` بعملة USD في حساب Test.

## 12. حالة مراحل التنفيذ

### المرحلة الأولى — Adapter والإعدادات: منفذة

- إضافة Kashier إلى `config/payments.php`.
- إضافة متغيرات البيئة والأخطاء المترجمة.
- تنفيذ إنشاء Payment Session.
- إعادة `sessionUrl` من خلال Response الحالية.

### المرحلة الثانية — Webhook: منفذة

- تنفيذ Signature verifier.
- Validation صارمة للـpayload والحقول الموقعة.
- تحويل الحالات وربط الحدث بمحاولة الدفع.
- تأكيد عدم تكرار الأثر.

### المرحلة الثالثة — Reconciliation: منفذة

- تنفيذ `fetchPayment()` عبر Verify Payment Session.
- اختبار الأمر والـScheduler الموجودين.
- إبقاء النتائج غير الحاسمة في `processing`.

### المرحلة الرابعة — التوثيق والاختبار الآلي: منفذة جزئيًا

- إضافة أمثلة Kashier إلى توثيق Checkout وPayment status.
- تشغيل Unit وFeature tests داخل Docker.
- تنفيذ سيناريوهات Sandbox الثلاثة بعد توفير بيانات Test.
- تحديث ملف تنفيذ S07 بما تم فعليًا.

### المرحلة الخامسة — الانتقال إلى Live: لم تبدأ

- إكمال Onboarding حساب Kashier.
- إنشاء مفاتيح Live منفصلة.
- تسجيل Live Webhook URL.
- تقييد Secret Key بأقل صلاحيات وIP allow-list إن كان عنوان السيرفر ثابتًا.
- تنفيذ عملية دفع حقيقية بمبلغ منخفض ومراجعتها من Dashboard وقاعدة البيانات.
- مراقبة Webhook failures وعمليات `processing` العالقة في أول أيام التشغيل.

## 13. معايير القبول

يعتبر التكامل مكتملًا عندما:

1. تنشأ Session من Kashier Test لكل خدمة وعملة معتمدة.
2. يعاد `checkout_url` دون تغيير كسر Response الحالية.
3. لا تخزن أوتمر بيانات بطاقة عبر النظام.
4. لا تفتح الخدمة من Redirect أوFrontend event.
5. يرفض Webhook غير الموقع أوالمعدل.
6. يطابق النظام المبلغ والعملة ومحاولة الدفع قبل تحويلها إلى `paid`.
7. لا يعالج Webhook المكرر مرتين.
8. تفتح الخدمة الصحيحة بعد نجاح الدفع فقط.
9. تعمل Reconciliation عند فقد Webhook.
10. تبقى Fake Gateway واختباراتها صالحة.
11. تعمل EGP وUSD فعليًا في Kashier Test account أويوثق قيد الحساب قبل Live.

## 14. الإعدادات التشغيلية المعتمدة حاليًا

تم تنفيذ القيم الافتراضية التالية، ويمكن تغيير القيم الرقمية والوسائل من Environment دون تعديل الكود:

1. **شكل Checkout:** Redirect باستخدام `sessionUrl`.
2. **وسائل الدفع:** `card,wallet` افتراضيًا عبر `KASHIER_ALLOWED_METHODS`.
3. **مدة Session:** 30 دقيقة افتراضيًا.
4. **عدد المحاولات داخل Session:** 3 افتراضيًا.
5. **Redirect URL:** قيمة موحدة مطلوبة في `KASHIER_REDIRECT_URL`.
6. **Webhook registration:** Endpoint ثابتة في Kashier Dashboard؛ لا يرسل `serverWebhook` داخل Session لتجنب مسارين للإشعار.
7. **USD:** مدعومة برمجيًا، ويظل تفعيلها على حساب Qader Test/Live شرطًا تشغيليًا يجب التحقق منه.

## 15. خارج النطاق الحالي

- Direct Card API.
- تخزين البطاقات أوSaved Cards.
- Recurring payments وSubscriptions.
- Refunds وPartial Refunds.
- Invoices.
- دفع التعاقد ورواتب المواهب.
- Bank transfer receipt upload.
- Payouts للمواهب.
- Apple Pay وInstallments وBNPL قبل اعتمادها وتفعيلها على حساب Kashier.

إضافة أي من هذه الوظائف لاحقًا تكون خطة منفصلة، ولا تغير أساس الـPayment Adapter الحالي.
