# S04B — تحويل عملة عرض سوق المواهب

الحالة: **تم التنفيذ والتحقق**  
تاريخ الإعداد: 10 ديسمبر 2026  
النطاق: تحويل الراتب التقريبي عند عرضه في سوق المواهب فقط، دون إنشاء دورة مالية أوتعديل بيانات الموهبة أوطلبات التعيين.

## 1. الهدف

يختار المستخدم عملة من واجهة سوق المواهب، فتظهر الرواتب التقريبية محولة إليها داخل:

- قائمة سوق المواهب.
- صفحة تفاصيل الموهبة.
- قائمة المواهب المختارة.
- بطاقات المواهب المقترحة كبدائل.

هذه القيمة للعرض فقط، ولا تستخدم في عروض التعيين أوالعقود أوالفواتير أوالدفع.

## 2. الوضع الحالي

- تحفظ الموهبة راتبها المتوقع وعملته الأصلية في:

  ```text
  talents.expected_salary_min
  talents.expected_salary_max
  talents.expected_currency_id
  ```

- يعيد `TalentMarketplaceCardResource` الراتب بعملته الأصلية.
- `currency_id` الحالي فلتر لعملة الموهبة الأصلية، وليس عملة عرض.
- العملات الفعالة متاحة بالفعل في Response فلاتر Marketplace.
- تم ربط مزود أساسي واحتياطي مع Cache يومية دون اتصال خارجي أثناء Requests.

## 3. القرارات المعتمدة

1. العملة الأساسية هي `USD`.
2. المزود الأساسي هو [ExchangeRate-API](https://www.exchangerate-api.com/).
3. المزود الاحتياطي هو [Frankfurter](https://frankfurter.dev/).
4. أسعار الصرف تحفظ كـSnapshot واحدة في Laravel Cache، وليس في جدول جديد.
5. الـFrontend يحتفظ باختيار المستخدم في State أوLocal Storage؛ لا نضيف عمودًا إلى `clients` ولا Endpoint لحفظ التفضيل.
6. يرسل الـFrontend `display_currency_id` مع طلبات Marketplace.
7. لا يتغير معنى `currency_id` الحالي ولا يحذف أو يعاد تسمية أي حقل قائم.
8. الراتب الأصلي يظل ظاهرًا في Response، وتضاف القيمة المحولة فقط.
9. التحويل لا يؤثر في الفلاتر أوالترتيب في هذه المرحلة؛ هو Presentation فقط.
10. لا يتصل Marketplace بالمزود الخارجي أثناء كل Request.
11. فشل التحويل لا يفشل Endpoint ولا ينتج `500`.

## 4. ما تم حذفه من الخطة الموسعة

لأن الميزة للعرض فقط، لا نحتاج إلى:

- `clients.marketplace_currency_id`.
- Endpoint مثل `PATCH /api/v1/client/preferences`.
- جدول `currency_exchange_rates`.
- جدول `currency_conversion_quotes`.
- Migrations جديدة.
- تخزين تاريخ أسعار الصرف.
- تحويل Salary Filters أوSalary Sorting.
- Platform Setting لإدارة عملة الأساس؛ تثبت `USD` في Configuration.

## 5. اختيار العملة في الـAPI

تضاف Query Parameter اختيارية:

```text
display_currency_id
```

إلى:

```http
GET /api/v1/client/workspaces/{workspace}/talent-marketplace
GET /api/v1/client/workspaces/{workspace}/talent-marketplace/{talent}
GET /api/v1/client/workspaces/{workspace}/talent-selections
```

وتستخدم داخليًا في Responses بطاقات `suggested-replacements` إذا أرسلها الـFrontend على مسارها.

Validation:

```text
nullable
integer
exists in active currencies
```

إذا لم ترسل، يعاد الراتب الأصلي فقط كما يحدث حاليًا.

يبقى `currency_id` الحالي مستقلًا ويستمر كفلتر للعملة الأصلية دون أي تغيير.

## 6. أسعار الصرف والـCache

### 6.1 شكل Snapshot الداخلي

يحفظ Key واحد في Laravel Cache:

```text
marketplace_exchange_rates:USD
```

مثال القيمة:

```json
{
  "base": "USD",
  "provider": "exchange_rate_api",
  "effective_at": "2026-12-10T00:00:00Z",
  "fetched_at": "2026-12-10T03:00:00Z",
  "rates": {
    "USD": "1.000000000000",
    "EGP": "50.000000000000",
    "SAR": "3.750000000000",
    "AED": "3.672500000000"
  }
}
```

معنى كل Rate:

```text
عدد وحدات العملة التي تساوي 1 USD
```

تحفظ Snapshot دون Expiration تلقائي، حتى تظل آخر قيمة ناجحة متاحة عند تعطل المزود. ويحدد `fetched_at` هل تحتاج إلى تحديث.

يعمل الحل مع `file` cache في بيئة الاختبار الحالية، ويمكنه العمل لاحقًا مع Redis دون تغيير كود التحويل.

### 6.2 ترتيب المزودين

عند تحديث Snapshot:

1. تجربة `ExchangeRate-API`.
2. عند Timeout أوHTTP error أوResponse غير صالحة، تجربة `Frankfurter`.
3. عند نجاح أحدهما، استبدال Snapshot كاملة في الـCache.
4. عند فشل الاثنين، الاحتفاظ بالـSnapshot القديمة دون تعديل.
5. لا تدمج أسعار المزودين في Snapshot واحدة.

### 6.3 المزامنة

Command بسيطة:

```bash
php artisan currencies:sync-display-rates
```

تشغل مرة يوميًا من Laravel Scheduler أوCron. بعد أول نشر تشغل مرة يدويًا لملء الـCache.

Marketplace requests تقرأ من الـCache فقط ولا تنتظر اتصالًا خارجيًا.

## 7. معادلة التحويل

لأن الأسعار مخزنة كعدد وحدات العملة لكل دولار:

```text
amount_in_usd = original_amount ÷ source_rate
display_amount = amount_in_usd × target_rate
```

مثال:

```text
Original: 50,000 EGP
1 USD = 50 EGP
1 USD = 3.75 SAR

50,000 ÷ 50 × 3.75 = 3,750 SAR
```

القواعد:

- `USD` سعرها دائمًا `1`.
- لا يعدل راتب الموهبة الأصلي.
- تقرب قيمة العرض إلى منزلتين.
- إذا كانت العملة الأصلية هي المطلوبة، تعاد نفس القيمة دون حاجة إلى Cache.
- إذا كان سعر المصدر أوالهدف غير موجود، يعاد الراتب الأصلي فقط مع بيان تعذر التحويل.

## 8. شكل Response

لا تتغير الحقول الحالية داخل `indicative_salary`، ويضاف `display`:

```json
{
  "indicative_salary": {
    "minimum": 3000,
    "maximum": 4500,
    "currency": {
      "id": 2,
      "code": "USD",
      "symbol": "$",
      "name": "US Dollar"
    },
    "display": {
      "minimum": 11250,
      "maximum": 16875,
      "currency": {
        "id": 3,
        "code": "SAR",
        "symbol": "ر.س",
        "name": "Saudi Riyal"
      },
      "rate_effective_at": "2026-12-10T00:00:00Z"
    },
    "conversion_unavailable": false
  }
}
```

عند عدم إرسال `display_currency_id`:

- يظل Response الحالي كما هو.
- لا تضاف `display` أو`conversion_unavailable` للحفاظ على أبسط توافق.

عند طلب التحويل وتعذره:

```json
{
  "display": null,
  "conversion_unavailable": true
}
```

## 9. الإعدادات

```dotenv
EXCHANGE_RATE_PROVIDER=exchange_rate_api
EXCHANGE_RATE_FALLBACK_PROVIDER=frankfurter
EXCHANGE_RATE_API_KEY=
EXCHANGE_RATE_BASE_CURRENCY=USD
FRANKFURTER_BASE_URL=https://api.frankfurter.dev/v2
```

- مفتاح المزود الأساسي يحفظ في Environment فقط.
- Frankfurter لا يحتاج API key.
- لا تسجل المفاتيح داخل Logs.
- يضاف Timeout محدود وRetry بسيط لكل مزود.

## 10. الملفات المنفذة

```text
app/Modules/V1/Currencies/
├── Application/
│   ├── Contracts/ExchangeRateProviderInterface.php
│   ├── DTOs/ExchangeRateSnapshot.php
│   └── Services/
│       ├── DisplayCurrencyConverter.php
│       └── DisplayExchangeRateSyncService.php
└── Infrastructure/ExchangeRates/
    ├── ExchangeRateApiProvider.php
    └── FrankfurterExchangeRateProvider.php
```

تم تنفيذ التعديلات في:

- `ListTalentMarketplaceRequest` لإضافة `display_currency_id`.
- `ListWorkspaceTalentSelectionsRequest` لإضافة نفس الباراميتر.
- `TalentMarketplaceService` لتحميل العملة المطلوبة وإجراء تحويل العرض.
- `TalentMarketplaceCardResource` لإضافة `display` عند طلب التحويل.
- Controllers لتمرير عملة العرض إلى الموارد.
- `config/services.php` وملفات `.env.example`.
- Console Command وScheduler.
- توثيق Scribe وأمثلة Responses.

لا توجد Models أوMigrations جديدة.

## 11. الاختبارات المنفذة

### منطق التحويل

- التحويل بين عملتين عبر USD.
- التحويل من وإلى USD.
- المصدر والهدف نفس العملة.
- التقريب إلى منزلتين.
- غياب سعر المصدر أوالهدف.
- تطبيع Response كل مزود إلى Snapshot موحدة.

### Feature

- القائمة والتفاصيل والاختيارات تعمل دون الباراميتر كما كانت.
- `display_currency_id` الصحيحة تضيف `display` فقط.
- رفض عملة غير موجودة أوغير فعالة بـ`422`.
- فشل التحويل يعيد الراتب الأصلي ولا يفشل Endpoint.
- `currency_id` القديم يحتفظ بسلوكه الحالي.
- لا تتغير الفلاتر أوالترتيب أوHiring Requests.

### Provider

- نجاح المزود الأساسي.
- استخدام Frankfurter عند فشل الأساسي.
- الاحتفاظ بالـSnapshot القديمة عند فشل المزودين.
- عدم دمج نتائج مزودين.
- عدم الاتصال الحقيقي بالإنترنت داخل الاختبارات.

## 12. خطوات النشر والتشغيل

1. إنشاء حساب ExchangeRate-API والحصول على المفتاح.
2. إضافة Environment variables على السيرفر.
3. تشغيل Seeders المحدثة:

   ```bash
   php artisan db:seed
   ```

4. مسح Configuration cache عند الحاجة:

   ```bash
   php artisan config:clear
   ```

5. ملء Snapshot أسعار الصرف أول مرة:

   ```bash
   php artisan currencies:sync-display-rates
   ```

6. التأكد من تشغيل Laravel Scheduler؛ الأمر مجدول يوميًا الساعة `04:00`.
7. يضيف الـFrontend Currency selector ويحفظ اختياره محليًا ويرسله مع الطلبات.

## 13. معايير القبول

- يستطيع الـFrontend طلب عرض الرواتب بعملة فعالة.
- تظهر القيمة المحولة دون تغيير الراتب الأصلي.
- لا توجد Migration أوتفضيلات مستخدم محفوظة في Backend.
- لا يجري Marketplace request اتصالًا خارجيًا.
- تعطل المزودين لا يعطل Marketplace.
- لا يتغير أي Route أوحقل قائم.
- لا يؤثر التحويل في طلبات التعيين أوالعروض أوالدفع.

## 14. خارج النطاق

- حفظ تفضيل العملة على حساب المستخدم.
- استخدام التحويل في البحث أوالفلترة أوالترتيب.
- تخزين تاريخ أسعار الصرف.
- استخدام الأسعار في الفواتير أوالمدفوعات.
- إنشاء Financial Quotes.
- تعديل رواتب المواهب أوالعروض تلقائيًا.
