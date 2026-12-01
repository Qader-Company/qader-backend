# مراجعة الأمان وتصميم النظام والقدرة الاستيعابية

تاريخ المراجعة: 2026-11-26  
النطاق: Backend API في مستودع Qader، وبيئة Docker المحلية، وإعدادات النشر المعلنة لبيئة الاختبار.  
الحالة: مراجعة ساكنة أولية. لم يتم تنفيذ فحص هجومي أو Load Test على `test.api.qadereg.com`.

## 1. الملخص التنفيذي

المشروع منظم إلى Modules واضحة، ويفصل بين بوابات Admin وClient وTalent وWebsite، ويستخدم Sanctum abilities وصلاحيات Admin وصلاحيات Workspace. توجد أيضًا معاملات وقفل سجلات في مسارات حساسة مثل تدوير التوكنات ومعالجة Webhooks.

تم إغلاق المخاطر الفورية الخاصة بعزل الاختبارات والاعتماديات، لكن النسخة لا تعد جاهزة للإنتاج قبل إكمال اختبارات الصلاحيات والتحقق التشغيلي من بيئة النشر:

1. `composer.lock` حدث وأصبح `composer audit` بلا تنبيهات معروفة.
2. PHPUnit أصبح معزولًا على SQLite داخل خدمة Docker مستقلة ومحميًا بـSafety Guard.
3. أوامر الصيانة وOTP الثابت محصوران في `local/testing`، وملفات Compose تفرض `production/testing` و`APP_DEBUG=false` بدل الاعتماد على ملف `.env` وحده.

بدأ تنفيذ مصفوفة الصلاحيات بين الحسابات وWorkspaces وأغلقت أول فجوة مؤكدة في صلاحية التوكن بعد تعطيل الحساب. أغلقت أيضًا مخاطر SVG وMIME spoofing وتسريب تفاصيل 404، وأضيفت Security Headers واختبارات CORS، وحدود Retry/Timeout للتكاملات الخارجية والـQueue. الأولوية التالية هي اختبارات الأداء التدريجية ومراقبة Queue والتكاملات على بيئة النشر النهائية.

## 2. صورة المعمارية الحالية

### 2.1 المكونات

- Laravel 13 / PHP 8.3.
- MySQL للبيانات الأساسية.
- Sanctum لتوكنات Access وRefresh وVerification وReset Password.
- Spatie Permission لصلاحيات Admin، ونظام Workspace Roles/Permissions مخصص للعملاء.
- Queue وScheduler للرسائل والإشعارات وتزامن حالات المقابلات والعروض والدفع.
- Spatie Media Library للملفات العامة والخاصة.
- Spatie Settings لإعدادات المنصة.
- تكاملات خارجية: Firebase، Google، Gemini، وبوابات الدفع عبر Adapter.

### 2.2 حدود الثقة

1. Public Website: التسجيل، الوظائف العامة، طلبات دعم التوظيف، ومحتوى الموقع.
2. Talent Portal: الملف الشخصي، الطلب، المقابلات، العروض، التقييم المدفوع، والإشعارات.
3. Client Portal: مساحات العمل، الأعضاء، الصلاحيات، Marketplace، طلبات التعيين، والدفع.
4. Admin Portal: الإدارة العامة، مراجعة المواهب، العملاء، الطلبات، الإعدادات، والتراش.
5. External Providers: Firebase وGoogle وGemini وبوابات الدفع.
6. Operations: أوامر Artisan، Queue Worker، Scheduler، التخزين، والمفاتيح السرية.

### 2.3 البيانات الحساسة

- كلمات المرور والتوكنات وOTP ومفاتيح API وService Accounts.
- بيانات الهوية والتواصل والسيرة الذاتية والبطاقة الضريبية.
- تقييمات المواهب وتقارير الخبراء وقرارات الرفض والبلاك ليست.
- الرواتب والعروض وطلبات التعيين والمقابلات.
- سجلات الدفع وPayloads الـWebhook.
- عضويات وصلاحيات مساحات العمل.

## 3. النتائج المؤكدة

### SEC-01 — مغلق للإنتاج — أوامر الصيانة متاحة بمفتاح API عام

الدليل:

- `routes/api.php`
- `app/Http/Controllers/MaintenanceCommandController.php`

المسار `/api/maintenance/{command}` يعتمد على `api.key` فقط، ويسمح بـ:

- `migrate-fresh`
- `rollback`
- `seed`
- `create-api-key`
- تشغيل Queue وStorage Link وأوامر أخرى.

القرار المعتمد: تسجيل المسار في بيئتي `local` و`testing` فقط، وعدم تسجيله أصلًا في `production`. لا تتطلب أوامر الصيانة تسجيل دخول لأنها مؤقتة وستحذف لاحقًا، لكنها تظل محمية بمفتاح API.

الأثر المتبقي: بيئة `testing` العامة تظل قابلة للحذف أوالتغيير عند تسريب مفتاحها. هذا خطر مقبول مؤقتًا حسب القرار الحالي، بشرط ألا تحتوي بيانات إنتاجية أوحقيقية وألا تشارك مفاتيح Production.

المعالجة المطلوبة:

1. تحقق حاليًا: لا يسجل Route إلا عندما تكون البيئة `local` أو`testing`.
2. قبل تحويل أي خادم إلى `production` يجب تشغيل `optimize:clear` ثم إعادة بناء Cache والتأكد من غياب Route من `route:list`.
3. عند انتهاء الحاجة، تحذف واجهة HTTP ويستبدل بها CI/CD أوcPanel Task محمي.

### SEC-02 — مغلق للإنتاج — OTP ثابت

الدليل: `app/Modules/V1/Authentication/Domain/Services/OtpService.php`.

القرار المعتمد: `123456` ثابت فقط في `local` و`testing`. في أي بيئة أخرى يولد النظام رقمًا عشوائيًا من ست خانات باستخدام `random_int()`.

الأثر المتبقي: أي حساب على بيئة `testing` يمكن توقع OTP الخاص به. لذلك يجب أن تكون بياناتها وهمية، وألا تشارك قاعدة البيانات أوالمفاتيح أوالتوكنات مع Production.

المعالجة المطلوبة:

1. تحقق حاليًا: Production وما يماثلها تستخدم كودًا عشوائيًا.
2. تحسين لاحق: تخزين Hash للـOTP بدل القيمة الصريحة.
3. الإبقاء على الصلاحية القصيرة، والاستخدام مرة واحدة، وحد المحاولات لكل بريد وغرض وIP.

### SEC-03 — مغلق حاليًا — اعتماديات كان بها تنبيهات أمنية

تم تشغيل:

```bash
composer audit --locked --no-interaction
```

النتيجة قبل المعالجة: 26 Advisory تؤثر في 9 حزم. كانت النسخ المهمة:

- `laravel/framework v13.24.0`
- `league/commonmark 2.9.0`
- `league/flysystem 3.35.2`
- Symfony Components `v7.4.15`

من النتائج تنبيه Critical في Laravel وعدة High في CommonMark وSymfony، إضافة إلى تنبيهات حديثة بتاريخ 2026-11-25.

المعالجة المنفذة:

1. حدث Laravel من `13.24.0` إلى `13.44.1`.
2. حدث Symfony Components المتأثرة إلى `7.4.24`، وCommonMark إلى `2.10.9`، وFlysystem إلى `3.36.0`.
3. أعيد تشغيل `composer audit --locked` وكانت النتيجة: `No security vulnerability advisories found`.
4. نجحت حزمة الاختبارات كاملة بعد التحديث: **95 اختبارًا و615 assertions**.

المتبقي التشغيلي: إضافة `composer audit --locked` كخطوة مانعة في CI عند تجهيز Pipeline.

### SEC-04 — Critical Operational Safety — PHPUnit غير معزول عن قاعدة التطوير

المعلن في `phpunit.xml` هو SQLite in-memory، لكن Docker يشارك `bootstrap_cache`، وكان Config Cache يحتوي إعداد MySQL. نتيجة ذلك اتصل PHPUnit بقاعدة `qader` المحلية ونفذ `RefreshDatabase` عليها.

الأثر الذي حدث أثناء المراجعة:

- أول `DROP TABLE` مؤكد في MySQL binlog: `2026-11-26 13:50:51 +02:00`.
- بعد إيقاف العمليات: 56 جدولًا، 26 migration، وعدد المستخدمين صفر.
- لم يحدث أي تغيير على `test.api.qadereg.com`.
- MySQL Binary Logs متاحة، لذلك Point-in-Time Recovery إلى ما قبل 13:50:51 محتمل.

المعالجة المطلوبة قبل تشغيل أي Test جديد:

1. قاعدة اختبار مستقلة فعليًا مثل `qader_test` أوSQLite داخل container.
2. عدم مشاركة `bootstrap/cache` بين App وTest، أوتشغيل `php artisan config:clear --env=testing` داخل بيئة اختبار منفصلة.
3. إضافة Guard في Test bootstrap يوقف الاختبارات إذا لم يكن اسم قاعدة البيانات مميزًا بوضوح للاختبار.
4. عدم تشغيل `RefreshDatabase` إطلاقًا على قاعدة يمكن أن تحتوي بيانات بشرية.
5. إضافة Backup تلقائي قبل أي Migration أوTest بيئي.

حالة المعالجة الحالية:

- أضيفت مسارات Cache مستقلة لـPHPUnit في `phpunit.xml` حتى لا يقرأ Config/Routes Cache الخاص بتطبيق Docker.
- أضيف Safety Guard إلى `tests/TestCase.php` قبل تشغيل Traits أوMigrations.
- يوقف الـGuard الاختبارات فورًا إلا إذا كانت البيئة `testing` والاتصال `sqlite` وقاعدة البيانات `:memory:`.
- أضيفت خدمة Docker باسم `test` بمتغيرات وStorage وBootstrap Cache مستقلة عن خدمات التطبيق.
- تعيد خدمة الاختبار بناء Package Discovery داخل Cache الاختبار المعزولة قبل PHPUnit، حتى تحمل Service Providers وSettings migrations دون الاعتماد على Cache التطبيق.
- أمر الاختبار المعتمد محليًا:

```bash
docker compose -p qader-backend-local -f compose.yaml -f compose.local.yaml run --rm test
```

- تم تشغيل الحزمة كاملة داخل الخدمة المعزولة بنجاح: **93 اختبارًا و610 assertions**.
- بعد إضافة اختبارات البيئة وحدود الصلاحيات والرفع وطبقة HTTP الأمنية وسجل API Key والمصادقة ومنطق الأعمال والتكاملات أصبح الإجمالي **147 اختبارًا و818 assertions**، ونجحت الحزمة كاملة داخل Docker.
- صحح اختبار الإشعارات ليطابق العقد الفعلي: إشعارات Talent وAdmin عامة لكل مستخدم، بينما إشعارات Client مرتبطة بعضوية Workspace ومسارها يحتوي معرفها.
- لم تعد الاختبارات تقرأ أوتكتب قاعدة MySQL المحلية؛ الـSafety Guard يوقفها قبل migrations إذا لم تكن `testing + sqlite + :memory:`.

### SEC-05 — مغلق — SVG عام وMIME spoofing في الملفات المرفوعة

طلبات Marketing Partner تسمح بـSVG، والملف يحفظ على Public disk ويعرض من `/storage/*`.

الأثر: SVG غير المنظف قد يحتوي محتوى نشطًا. خطورته تعتمد على طريقة عرضه في المتصفح والـFrontend، لكنه سطح XSS غير ضروري.

المعالجة المنفذة:

1. أزيل SVG من قواعد إنشاء وتحديث Marketing Partners ومن Media Collection نفسها.
2. أضيفت قاعدة مشتركة `SecureUploadedFile` تتحقق من المحتوى الفعلي وتوقيع الملف، وليس الاسم أوMIME المرسل فقط.
3. عممت القاعدة على صور Admin وWorkspace وMarketing، وعلى CV في Onboarding وResume Parser وJob Submissions، وعلى صور المشاريع والبطاقة الضريبية.
4. تتحقق الصور النقطية عبر `getimagesize` مع تطابق الامتداد وMIME الفعلي.
5. تتحقق PDF وDOC من Magic Bytes، وتتحقق DOCX من بنية ZIP ووجود `[Content_Types].xml` و`word/document.xml`.
6. ثبتت مجموعة الاختبار أن القواعد السابقة كانت تقبل SVG باسم `.png` ومحتوى تنفيذيًا باسم `.pdf`، وأن القاعدة الجديدة ترفض الحالتين وتقبل PDF وDOCX صالحين.
7. أضيف `X-Content-Type-Options: nosniff` إلى Public Storage fallback، واختبارات تمنع Path Traversal أوخدمة ملف من Private disk عبر `/storage`.

المتبقي المتقدم: فحص malware فعلي عند توفر خدمة أوClamAV، وFuzzing لملفات تالفة وضخمة على بيئة مخصصة.

### SEC-06 — مغلق — رسائل 404 تكشف أسماء Models والمعرفات

معالج `ModelNotFoundException` يعيد رسالة الاستثناء نفسها. ظهر عمليًا نص مثل:

`No query results for model [...] 7`

المعالجة المنفذة:

1. فصل معالجة `ModelNotFoundException` عن رسائل 404 التجارية المقصودة.
2. Model IDs غير الموجودة تعيد رسالة عامة دون اسم Model أوالمعرف المطلوب.
3. تحفظ تفاصيل Model والمعرفات والمسار والمستخدم في Log داخلي منظم.
4. Routes غير الموجودة تعيد الرسالة العامة نفسها، بينما تظل رسائل الأعمال المترجمة مثل عدم وجود Application أوEvaluation كما هي.
5. حدثت أمثلة Scribe التي كانت تعرض نص Eloquent الداخلي.
6. أضيف اختبار يثبت عدم وجود اسم `HiringRequestItem` أوالمعرف المرسل في Response.

المتبقي الاختياري: إضافة Correlation ID موحد للـResponse والـLog لتسهيل تتبع الحوادث.

### SEC-07 — معالجة تشغيلية مكتملة — سجل استخدام مفتاح API

`CheckApiKey` يسجل كل وصول صحيح في قاعدة البيانات مع IP وFull URL.

المخاطر:

- إذا كان المفتاح داخل تطبيق Frontend أوMobile فهو ليس Secret فعليًا.
- جدول Access Events قد ينمو بسرعة ويضغط MySQL.
- `fullUrl()` قد يسجل Query Parameters حساسة مستقبلًا.

المعالجة المنفذة:

1. توقف السجل عن حفظ `fullUrl()`؛ يحفظ الآن HTTP method والمسار فقط دون Host أوQuery Parameters أوقيمة API Key.
2. أصبح التسجيل قابلًا للتعطيل عبر `API_KEY_ACCESS_LOG_ENABLED` دون تعطيل التحقق من المفتاح نفسه.
3. أضيف Retention قابل للضبط عبر `API_KEY_ACCESS_LOG_RETENTION_DAYS` وقيمته الافتراضية 30 يومًا.
4. أضيف تنظيف يومي مجدول عند 03:00 يحذف السجلات القديمة على دفعات، مع Index على `created_at` لتقليل كلفة التنظيف.
5. تغطي الاختبارات عدم تسرب Query secrets أوالمفتاح، وعدم تسجيل الطلبات غير الصحيحة، وتعطيل التسجيل، والحذف الانتقائي حسب مدة الاحتفاظ.

المتبقي المعماري عند تجهيز بيئة الإنتاج النهائية:

1. اعتبار مفتاح التطبيق Identifier/Quota key فقط، وليس بديلًا للمصادقة والصلاحيات.
2. فصل مفاتيح Website/Mobile/Operations مع إمكانية التدوير والإبطال.
3. نقل التحليلات بعيدة المدى إلى Aggregation أومنصة Logs خارجية إذا ظهرت حاجة فعلية لها.

### SEC-08 — مكتمل في ملفات النشر — تثبيت البيئة ووضع Debug

المعالجة المنفذة:

- `compose.production.yaml` يفرض `APP_ENV=production` و`APP_DEBUG=false` على App وQueue وScheduler.
- `compose.testing.yaml` يفرض `APP_ENV=testing` و`APP_DEBUG=false` على الخدمات نفسها.
- أضيف `CORS_ALLOWED_ORIGINS` إلى مثال Docker بدل الاعتماد الصامت على localhost.
- أضيف المسار المتوقع لملف Firebase الخاص إلى مثال Docker؛ الملف الفعلي داخل `storage/app/private` ومغطى بـ`.gitignore`.
- تم التحقق من صحة ملفي Compose.
- تم تشغيل التطبيق فعليًا بـ`APP_ENV=production` وكانت نتيجة البحث عن Maintenance routes فارغة `[]`.
- تم تشغيله بـ`APP_ENV=testing` وظهر Route الصيانة محميًا بـ`CheckApiKey` كما هو معتمد.
- Scribe يضيف مسارات التوثيق في `local` فقط وفق الإعداد الحالي.

المتبقي عند النشر: ضبط Origin الفعلي وعدم ترك قيمة المثال، وتشغيل `optimize:clear` قبل بناء Cache جديد.

### SEC-09 — معالجة أولية مكتملة — التوكن يظل صالحًا بعد تعطيل الحساب

كان فحص نشاط الحساب يتم عند تسجيل الدخول وإصدار بعض التوكنات، لكن Access Token صادر بالفعل كان يستطيع الاستمرار في الوصول إلى API بعد تحويل `is_active` إلى `false`.

المعالجة المنفذة:

1. أضيف `EnsureActiveApiUser` إلى Middleware العامة لكل مسارات API.
2. عند اكتشاف حساب غير نشط ترفض العملية بـ`403` ورسالة عامة، وتحذف جميع توكنات وأجهزة المستخدم المسجلة.
3. أضيف اختبار يثبت رفض التوكن القديم وحذفه من `personal_access_tokens`.

مصفوفة BOLA المنفذة في هذه الدفعة تغطي:

- منع Talent وClient وAdmin tokens من عبور حدود البوابات.
- منع Admin بلا الصلاحية المطلوبة من وحدة محمية.
- منع Talent من قراءة دفع أوCV يخص Talent آخر.
- منع Client من قراءة دفع يخص Owner آخر.
- منع عضو Workspace بلا صلاحية Marketplace من قراءة السوق.
- التحقق أن الدفع يظل متاحًا عبر Workspace صحيحة لنفس المالك.
- منع تمرير Hiring Request Item تابع لمساحة عبر Workspace أخرى، حتى عندما يملك المستخدم المساحتين.
- منع Talent من عرض أو قبول أو رفض أو إرسال Counter Offer لعنصر Talent آخر.
- منع Client من عرض أو الرد على Hiring Interview عبر Workspace لا يتبعها العنصر.
- منع Admin كامل الصلاحيات من تعديل عنصر Hiring Request مسند إلى Admin آخر.
- منع تبديل معرفات Team Members وWorkspace Roles بين مساحات العمل في عمليات القراءة والتعديل والحذف.
- التأكد بعد كل محاولة مرفوضة من عدم تغيير الحالة أوالأسباب أوالقرارات أوالردود في قاعدة البيانات.

أثناء الاختبار ظهر خطأ `500` في قراءة دفع العميل بسبب Scoped Binding حاول استدعاء علاقة `Workspace::payments()` غير الموجودة. عطل الـScoped Binding لهذا المسار فقط، مع الإبقاء على فحص `owner_client_id` الصريح في Controller. أصبح السيناريو الصحيح يعيد `200` ومالك آخر يحصل على `404`.

نتيجة التحقق:

- الاختبارات المستهدفة المتعلقة بالحدود: **37 اختبارًا و290 assertions**.
- الحزمة كاملة: **123 اختبارًا و709 assertions**.

الحالة: هذه تغطية أولى عالية الخطورة وليست إغلاقًا كاملًا لمصفوفة BOLA؛ ما زالت عمليات Mutation والموارد المتداخلة المذكورة في القسم التالي بحاجة إلى تغطية منهجية.

### SEC-10 — مكتمل في التطبيق — Security Headers وCORS

المعالجة المنفذة:

- أضيفت Headers التالية لكل استجابات التطبيق، بما فيها الأخطاء:
  - `X-Content-Type-Options: nosniff`
  - `X-Frame-Options: DENY`
  - `Referrer-Policy: strict-origin-when-cross-origin`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- يضاف `Strict-Transport-Security: max-age=31536000; includeSubDomains` في بيئة `production` فقط.
- ثبتت Origins المعتمدة في أمثلة البيئة: `https://qader-frontend.vercel.app` و`https://qadereg.com`.
- تنظف قائمة Origins من المسافات والقيم الفارغة قبل استخدامها.
- اختبارات Preflight تثبت السماح للدومينين وعدم إرسال `Access-Control-Allow-Origin` إلى Origin غير معروف.

المتبقي التشغيلي: التأكد بعد النشر من مسح Config Cache، ومن أن Reverse Proxy يمرر HTTPS بصورة صحيحة، ثم فحص Headers من الدومين الفعلي.

### SEC-11 — فحص خارجي منفذ — OWASP ZAP Baseline

نفذ فحص سلبي محدود على `https://test.api.qadereg.com` بعد تفعيل HTTPS redirect وضبط CORS والكوكيز الآمنة. استخدم ZAP Baseline مع Spider لمدة دقيقة واحدة فقط، دون Active Scan أوهجمات أوضغط.

النتيجة:

- `FAIL`: صفر.
- الفحص الأول: `PASS` عددها 59 و`WARN` عددها 9.
- بعد المعالجة وإعادة الفحص: `PASS` عددها 62 و`WARN` عددها 6 على 8 روابط عامة فقط.
- التحويل من HTTP إلى HTTPS يعمل بتحويل واحد `301` دون Loop.
- TLS صالح، وCORS يسمح فقط بـ`qadereg.com` و`qader-frontend.vercel.app`، والكوكيز تحمل `Secure`.

المعالجات التي تحققت في إعادة الفحص:

1. أصبح HSTS موجودًا على استجابات HTTPS واجتاز قاعدة ZAP.
2. أضيفت CSP واجتازت قاعدة غياب CSP.
3. عطل `expose_php` واختفى `X-Powered-By` وإصدار PHP من الاستجابات.
4. رقي الخادم إلى PHP 8.4، واجتاز فحص إصدار التقنية المعروف بثغرات.
5. فعل امتداد `fileinfo` لإصدار PHP الجديد بعد أن ظهر تعطله في خدمة الصور وMedia Library، وعادت الصور إلى `200 image/png`.

تحذيرات مقبولة أوغير مؤثرة حاليًا:

- `XSRF-TOKEN` دون HttpOnly متوقع لأن تطبيقات الويب تحتاج قراءته؛ Session cookie نفسها تحمل HttpOnly وSecure.
- Cache directives وNon-Storable Content على صفحة الترحيب العامة ليست تسريبًا أمنيًا.
- Session Management detection مجرد اكتشاف لوجود كوكيز.
- COEP غير مطلوب حاليًا للـAPI، وقد يؤدي تفعيله دون حاجة إلى كسر موارد خارجية.
- `style-src 'unsafe-inline'` مقصور حاليًا على CSS الثابت داخل صفحة الترحيب؛ لا يسمح Inline JavaScript، ويمكن استبداله لاحقًا بـNonce أوملف CSS خارجي إذا أصبح إغلاق التحذيرات المنخفضة مطلوبًا.

### SEC-12 — معالجة أولية مكتملة — Authentication token lifecycle وOTP

المعالجة والاختبارات المنفذة:

1. ثبت أن تدوير Refresh Token يبطل Access وRefresh السابقين، وأن التوكن الجديد وحده يظل صالحًا.
2. ثبت أن Logout يبطل عائلة التوكن الحالية كاملة، وليس Access Token فقط.
3. ثبت أن Reset Password يبطل كل الجلسات السابقة وReset Token نفسه بعد الاستخدام.
4. غطيت OTP بحسب Portal والغرض، ومنعت Replay، واختبرت انتهاء الصلاحية وحذف الرمز المنتهي.
5. وحدت رد Reset Password Verification للبريد غير الموجود وOTP الخاطئ لمنع كشف وجود البريد.
6. ثبت أن Login يعيد نفس Status والرسالة للحساب غير الموجود أوغير النشط أوكلمة المرور الخاطئة.

النتيجة المستهدفة: 8 اختبارات و32 assertion، والحزمة كاملة 135 اختبارًا و756 assertions.

المتبقي المتقدم: قياس فروق زمن الاستجابة ضد Enumeration، واختبارات Concurrency فعلية لتدوير Refresh Token على MySQL، لأن SQLite داخل الاختبارات لا يحاكي Locks وتزامن الاتصالات بدقة.

### SEC-13 — معالجة أولية مكتملة — Business logic وIdempotency

المعالجة والاختبارات المنفذة:

1. ثبت أن الرد النهائي على العرض لا يمكن استبداله بعد القبول، وأن محاولة الرفض أوCounter Offer لاحقًا تعيد Conflict دون إنشاء عرض جديد.
2. ثبت أن الطرف نفسه لا يستطيع تأكيد موعد المقابلة مرتين، ولا يتغير الرد النهائي بعد تسجيله.
3. ثبت أن طلب Checkout مكرر يعيد نفس Payment والمحاولة النشطة، وأن الدفع المكتمل لا ينشئ محاولة جديدة.
4. ثبت أن Webhook فشل متأخر لا يعكس دفعة أصبحت `paid`، بينما يسمح بوصول حدث `paid` صحيح متأخر بعد حدث فشل سابق.
5. أضيفت بصمة SHA-256 إلى Job Form Submission تشمل الوظيفة والهوية والإجابات ومحتوى CV. إعادة نفس الطلب بالمفتاح نفسه تعيد السجل الأصلي، لكن تغيير المحتوى مع المفتاح نفسه يعيد `409` بدل قبول بيانات متعارضة بصمت.
6. العمود الجديد nullable للحفاظ على توافق السجلات القديمة؛ التحقق الكامل بالبصمة يطبق على التقديمات الجديدة بعد Migration.
7. أضيفت بيئة MySQL 8.4 مؤقتة ومعزولة لاختبارات التزامن، مع Safety Guard يرفض التشغيل إلا على `mysql-concurrency/qader_concurrency_test`، ولا تستخدم Volume قاعدة التطوير.
8. ثبت باتصالات متوازية فعلية أن قرارًا نهائيًا واحدًا فقط يفوز في العرض، وأن Checkout المتزامن ينشئ Payment ومحاولة واحدة، وأن `paid` يفوز أمام Webhook فشل متزامن، وأن إعادة Job Submission المتزامنة بالمفتاح نفسه تنتج سجلًا واحدًا.
9. نقل قفل نسخة Job Form المنشورة قبل فحص مفتاح منع التكرار، حتى لا يجتاز طلبان متزامنان الفحص ثم يحاولا إنشاء سجلين بالمفتاح نفسه.

نتيجة التحقق المستهدف: **30 اختبارًا و215 assertions**، والحزمة كاملة **140 اختبارًا و776 assertions**.

اختبارات MySQL المتزامنة: **4 اختبارات و17 assertions**. أمر التشغيل المعزول:

```bash
docker compose -p qader-backend-concurrency \
  -f compose.yaml -f compose.local.yaml -f compose.mysql-test.yaml \
  run --rm concurrency-test -c phpunit.mysql.xml --no-progress
```

المتبقي المتقدم: توسيع اختبارات MySQL لتغيير موعد المقابلة وCounter Offer، واختبار تعطل Queue أثناء Webhook. اختبارات SQLite العادية تظل مستقلة وسريعة، بينما حزمة MySQL تشغل فقط عند طلب اختبار Locks والتزامن.

### SEC-14 — معالجة أولية مكتملة — Resilience للتكاملات الخارجية والـQueue

المعالجة والاختبارات المنفذة:

1. أضيفت حدود Timeout وConnect Timeout وإعادة محاولة قابلة للضبط لإرسال Firebase عبر متغيرات البيئة.
2. يعاد إرسال FCM فقط عند رد صريح `429` أو`5xx`؛ لا يعاد تلقائيًا عند انقطاع الاتصال لأن نتيجة الإرسال غير معروفة وقد يؤدي التكرار إلى Push مزدوج.
3. فشل جهاز FCM واحد لا يلغي إشعار قاعدة البيانات ولا يمنع إرسال الإشعار للأجهزة الأخرى، وثبت ذلك باختبار يحاكي تعطل المزود.
4. أضيفت إعادة محاولة قابلة للضبط إلى Gemini Resume Parser عند انقطاع الاتصال أو`429` أو`5xx`، بينما أخطاء الطلب الدائمة مثل `400` تفشل مباشرة دون Retry غير مفيد.
5. ثبت باختبار أن Gemini ينجح بعد تعطل مؤقت، وأن خطأ `400` ينفذ طلبًا واحدًا فقط.
6. وحدت Jobs الحرجة الخاصة بـPayment Webhook وDomain Notifications وPlatform Notifications على ثلاث محاولات مع Backoff بقيم `10, 30, 90` ثانية.
7. أضيف اختبار لتعطل Google Calendar أثناء تأكيد Hiring Interview، وثبت أن Transaction تعيد المقابلة إلى `awaiting_admin_confirmation` ولا تحفظ Meeting URL أوحدث تأكيد جزئيًا.
8. لم تتغير أي Routes أوRequest/Response contracts ضمن هذه المعالجة.
9. اختبر Database Queue وLaravel Worker فعليًا: فشل Payment Webhook مؤقتًا ثم نجح في المحاولة التالية دون تكرار Event أوPayment، كما انتقل Job آخر إلى `failed_jobs` بعد استنفاد ثلاث محاولات دون تغيير حالة الدفع جزئيًا.

نتيجة التحقق: أضيفت **7 اختبارات و40 assertions** لحالات resilience، والحزمة الحالية كاملة **147 اختبارًا و818 assertions**.

المتبقي التشغيلي:

- مراقبة `failed_jobs` وعمر أقدم Job ونسب فشل كل مزود في بيئة النشر النهائية.
- إضافة Alerting عند تكرار فشل Firebase أوGemini أوGoogle Calendar أوPayment Webhooks.
- إعادة اختبار Worker/Queue على MySQL في بيئة Staging الفعلية للتأكد من السلوك تحت انقطاع العملية نفسها، بعد ثبوت دورة Retry و`failed_jobs` داخل بيئة الاختبار المعزولة.
- تحديد سياسة Dead-letter أوإعادة المعالجة اليدوية عند تجهيز بنية الإنتاج.

## 4. نقاط جيدة موجودة بالفعل

- فصل Portal abilities داخل Sanctum.
- Access/Refresh token families مع تدوير وإبطال الأسرة وقفل السجل أثناء refresh.
- Workspace access يعيد 404 لغير الأعضاء لتقليل تسريب الوجود، ثم يتحقق من الصلاحية.
- التحقق من ملكية الموارد في عدد من المسارات المتداخلة، مثل Hiring Requests وInterviews وJob Submissions.
- ملفات CV والبطاقات الضريبية تحفظ على Private disk وتقدم من Endpoints محمية.
- Webhook الدفع يتحقق من HMAC في Fake Gateway، ويتحقق من المبلغ والعملة، ويستخدم Event uniqueness وDB locks.
- Rate limits موجودة للتسجيل والدخول وOTP والـCV parser وJob Submissions وPayment Webhooks.
- `APP_DEBUG=false` موجود في أمثلة Docker/الإنتاج.
- Service account JSON غير متتبع في Git حسب الفحص الحالي.

## 5. اختبارات أمنية مطلوبة بعد الاحتواء

### P0 — Authorization Matrix / BOLA

الحالة: بدأ التنفيذ ونجحت الحدود الأساسية الموضحة في `SEC-09`. المطلوب التالي هو استكمال كل عمليات القراءة والتعديل والحذف التالية، وليس الاكتفاء بعينة Endpoints.

إنشاء حسابين على الأقل لكل Portal، ومساحتي عمل، ثم محاولة تبديل كل IDs في:

- Workspace، Members، Roles، Trash.
- Hiring Requests، Items، Offers، Interviews.
- Marketplace، Selections، Expert Opinion، Payments.
- Talent Application، Evaluation، CV، Interview slots.
- Admin nested resources مثل Clients/Workspaces وJob Forms/Submissions.

النتيجة الصحيحة دائمًا: 404 أو403 بدون تسريب بيانات، وعدم تنفيذ أي Mutation.

### P0 — Authentication

الحالة: غطيت دورة حياة التوكن وOTP الأساسية في `SEC-12`. المتبقي اختبارات التزامن وقياس Timing وBrute-force على بيئة مخصصة.

- OTP replay/brute force/expiry وربط الغرض والبوابة والبريد.
- Refresh token reuse بعد rotation.
- Tokens بعد logout/reset/suspend/soft delete.
- خلط Talent token مع Client/Admin routes.
- Enumeration بالبريد واختلاف زمن/رسالة الاستجابة.

### P1 — Business Logic

الحالة: غطيت ثوابت الحالة والتكرار الموضحة في `SEC-13`، ثم اختبرت الاتصالات المتوازية فعليًا على MySQL للعروض وCheckout وWebhooks وJob Submissions، وأضيفت سياسات Retry/Backoff الأساسية في `SEC-14`.

المتبقي:

- إضافة سباق Counter Offer مقابل قبول أوإرسال نسخة عرض جديدة.
- توسيع اختبارات تداخل المقابلات وإعادة الجدولة لكل الأطراف والحالات الطرفية على MySQL.
- اختبار استرجاع المعالجة بعد انقطاع Queue أثناء معالجة Webhook.

### P1 — Uploads وIntegrations

الحالة: اكتملت الحماية الأساسية المحلية للأنواع والأحجام والتوقيعات وعزل التخزين كما هو موضح في `SEC-05`، واكتملت معالجة Timeout/Retry/Rollback الأولية للتكاملات في `SEC-14`. ما يلي يظل مطلوبًا للفحص المتقدم والتشغيل:

- MIME spoofing وملفات كبيرة وZIP bombs ووثائق تالفة.
- SVG active content.
- التأكد من عدم إظهار CV/Tax Card عبر Public Storage.
- مراقبة وAlerting واختبار فشل Worker طويل المدى لـGemini وGoogle وFirebase.
- عدم تسجيل Service credentials أوTokens أوCV content في Logs.

### P1 — Security Configuration

- TLS وHSTS وSecurity headers وCORS الفعلي.
- Trusted proxies/host handling على cPanel.
- Directory listing و`.env` وGit وstorage/log exposure.
- تعطيل Docs وDebug وTelescope/Pulse خارج Local حسب المطلوب.
- صلاحيات ملفات `storage/app/private` وملف Firebase.

## 6. خطة القدرة والاستقرار

لا يبدأ Load Test قبل إصلاح SEC-03 وSEC-04، والتحقق التشغيلي من SEC-01 وSEC-02، وأخذ موافقة صريحة على الضغط.

### 6.1 سيناريوهات القياس

1. Public reads: Website، Jobs، Master Data.
2. Authentication bursts: Login وOTP، بأحجام صغيرة ومحكومة.
3. Marketplace filters والتصفح والبحث.
4. Hiring request details وقوائم العروض.
5. Upload CV وحفظ onboarding، بدون إرسال ملفات حساسة حقيقية.
6. Queue-heavy flows: Mail/FCM/Webhooks.

### 6.2 مؤشرات النجاح

- p50/p95/p99 latency.
- Requests/sec وError rate وTimeout rate.
- MySQL connections وslow queries وlock waits.
- Queue depth، عمر أقدم Job، failed jobs.
- CPU/RAM/IO/entry processes وحدود CloudLinux الفعلية.
- حجم Logs وAPI access events ونمو جداول Sessions/Cache/Jobs.

### 6.3 مخاطر الاستضافة الحالية

- الخادم الحالي Shared cPanel مؤقت، ولا يوفر SSH أوDocker أوRedis، ولا يدعم `storage:link`.
- اسم الباقة `3GPackage` لا يكفي لمعرفة RAM/CPU/IO/Entry Processes الفعلية.
- Shared hosting يجعل النتائج مرتبطة بقيود CloudLinux والجيران على الخادم.
- Database Queue وDatabase Session هما البديل العملي المؤقت في غياب Redis، لكنهما يزيدان ضغط MySQL.
- Scheduler ينفذ عدة عمليات كل دقيقة؛ يجب ضمان Cron واحد فقط من cPanel. عدم وجود SSH لا يمنع Cron إذا كانت صفحة Cron Jobs متاحة، لكن يجب معرفة مسار PHP ومسار `artisan` الصحيحين.
- إذا لم تتوفر Cron Jobs أيضًا، فلن تعمل تلقائيًا مزامنة حالات المقابلات، وانتهاء العروض، وتذكيرات الإشعارات، وتنظيف التراش، وتسوية المدفوعات.
- تشغيل `queue:work --stop-when-empty` من Maintenance Endpoint حل مؤقت وليس Worker دائمًا، ويجب استدعاؤه دوريًا من Cron محمي. وإلا ستتراكم رسائل البريد وFCM وWebhooks المؤجلة في جدول `jobs`.
- File Cache مناسب مؤقتًا لعقدة واحدة، لكنه لا يدعم توسعًا أفقيًا موثوقًا. Database Cache أكثر اتساقًا لكنه يضيف حملًا على MySQL.
- لأن `storage:link` غير مدعوم، يعتمد المشروع مؤقتًا على `PublicStorageController` لخدمة ملفات Public disk عبر `/storage/{path}`. هذا أبطأ من خدمة الملفات مباشرة من Apache/Nginx ويستهلك PHP process في كل صورة.
- الملفات الخاصة مثل CV والبطاقة الضريبية يجب أن تبقى على Private disk وتقدم فقط من Endpoints محمية، ولا تنقل إلى `public_html`.
- سجل API Key لكل طلب قد يتحول إلى Hot Write table.

### 6.4 إعداد مؤقت مناسب لخادم cPanel الحالي

```dotenv
APP_ENV=testing
APP_DEBUG=false
CACHE_STORE=file
QUEUE_CONNECTION=database
SESSION_DRIVER=database
FILESYSTEM_DISK=public
```

ملاحظات:

- `APP_ENV=testing` يعني أن Maintenance Endpoint وOTP الثابتة يعملان عمدًا على هذا الخادم المؤقت.
- يجب استخدام بيانات وهمية فقط، ومفتاح API مختلف تمامًا عن Production المستقبلية.
- يجب ضبط صلاحيات الكتابة لـ`storage` و`bootstrap/cache` ومنع الوصول العام إلى `.env` و`storage/app/private`.
- يجب تنظيف جداول `jobs` و`failed_jobs` و`sessions` و`api_key_access_events` وفق Retention واضحة.
- عند الانتقال للاستضافة النهائية: `APP_ENV=production`، إزالة Maintenance HTTP flow، استخدام Worker دائم وRedis أوQueue مُدارة، وخدمة Public assets مباشرة من Web server أوObject Storage.

### 6.5 نتيجة Public Read Smoke المحلية

أضيف Runner قابل لإعادة الاستخدام في `tests/Load/public-read-smoke.php`. يعمل فقط في `local/testing`، ويقرأ مفتاح API نشطًا داخليًا أوينشئ مفتاحًا مؤقتًا دون طباعته ثم يحذف المفتاح وسجلاته بعد النهاية.

نفذ الاختبار من داخل شبكة Docker على ثمانية Endpoints عامة للقراءة، بإجمالي **160 طلبًا** وConcurrency قدرها **5** لكل دفعة:

- نجح **160/160** طلبًا دون أخطاء HTTP أوConnection errors.
- أعلى `p95` كانت لصفحة Website settings: **200.4ms**.
- تراوحت بقية قيم `p95` بين **73.1ms** و**111.3ms**.
- أعلى زمن منفرد كان **277.3ms**.
- لم يترك Runner أي API keys مؤقتة في قاعدة البيانات.

أمر إعادة التشغيل محليًا:

```bash
docker compose -p qader-backend-local -f compose.yaml -f compose.local.yaml \
  exec -e SMOKE_REQUESTS=20 -e SMOKE_CONCURRENCY=5 \
  app php tests/Load/public-read-smoke.php
```

هذه نتيجة Smoke وليست Capacity benchmark؛ تثبت سلامة المسارات تحت تزامن خفيف فقط، ولا تستخدم لاستنتاج قدرة خادم الإنتاج أوShared cPanel.

نفذ بعد ذلك Smoke خارجي محدود على `https://test.api.qadereg.com` باستخدام **5 طلبات لكل Endpoint** وConcurrency قدرها **2**، بإجمالي **40 طلبًا**:

- نجح **40/40** طلبًا دون أخطاء أوTimeouts.
- تراوح متوسط زمن الاستجابة بين **574.0ms** و**793.5ms**.
- تراوحت `p95` بين **714.6ms** و**1154.7ms**.
- أعلى زمن ظهر في Website settings وبلغ **1154.7ms**، ثم Countries وبلغ **1022.8ms**.
- نتيجة Testing أبطأ بوضوح من Local، وهو متوقع جزئيًا بسبب الشبكة وقيود Shared cPanel وكتابة سجل API Key لكل طلب.

لا توجد إشارة فشل وظيفي تحت هذا الحمل الخفيف، لكن تخطي `p95` لثانية في مسارين يستحق إعادة القياس على Staging مماثلة للإنتاج مع مراقبة MySQL وPHP workers قبل اعتماد أي هدف أداء نهائي.

أضيف أيضًا Authenticated Smoke معزول في:

- `tests/Load/authenticated-read-smoke.php`
- `tests/Load/run-authenticated-smoke.sh`

ينشئ Runner قاعدة SQLite مؤقتة، ينفذ migrations وseed لحسابات Demo داخلها، ويشغل أربعة PHP workers ثم يحذف الحاوية والقاعدة والتوكنات بالكامل. لا يلمس قاعدة Local أوTesting المشتركة.

النتيجة باستخدام Concurrency قدرها **2**:

- نجح **59/59** طلبًا محميًا دون أخطاء.
- شملت السيناريوهات Login للبوابات الثلاث، و`auth/me`، وTalent profile/offers، وClient workspaces/options، وAdmin dashboard/options.
- تراوحت `p95` لعمليات Login بين **791.1ms** و**958.9ms**؛ التكلفة الأعلى متوقعة بسبب Password hashing وإصدار Access/Refresh tokens.
- تراوحت `p95` لقراءات البوابات بين **50.9ms** و**196.9ms**.
- لم ينفذ الاختبار أي قرارات عروض أومقابلات أوCheckout أوعمليات كتابة تجارية.

أمر التشغيل:

```bash
docker compose -p qader-backend-local -f compose.yaml -f compose.local.yaml \
  run --rm --entrypoint /bin/sh test tests/Load/run-authenticated-smoke.sh
```

### 6.6 فحص Query Budget وN+1

أظهرت المراجعة أن Talent offers وClient workspaces تحمل العلاقات المطلوبة مسبقًا عبر Eager Loading، ولم يظهر فيهما N+1 مباشر. ظهر N+1 مؤكد في `PublicTalentShowcaseService`: كان ينفذ استعلام مواهب مستقلًا لكل Professional Field.

المعالجة المنفذة:

- استبدلت الاستعلامات المتكررة بترتيب `ROW_NUMBER() OVER (PARTITION BY professional_field_id ...)` لاختيار أفضل أربع مواهب لكل مجال في استعلام واحد.
- تحمل المواهب وعلاقات Job title وCountry وCurrency وSkills مرة واحدة، ثم تجمع النتائج في الذاكرة دون تغيير Response contract.
- أضيف Query Budget test بستة مجالات يثبت بقاء عدد الاستعلامات عند **12 أوأقل** بدل نموه خطيًا مع عدد المجالات.
- نجح التنفيذ على SQLite في الاختبارات وعلى MySQL 8.4 المحلية عبر Public API smoke.
- الحزمة كاملة بعد التحسين: **147 اختبارًا و818 assertions**.

## 7. تحسينات الاختبارات وCI

1. Test database مستقل مع Guard يمنع اسم قاعدة غير اختباري.
2. CI jobs: PHPUnit، Composer Audit، static analysis، lint، migration up/down smoke test.
3. Feature tests سلبية للصلاحيات، لا تكتفي بالـhappy path.
4. اختبارات Contract للـresponses حتى لا تنكسر تطبيقات Frontend.
5. تشغيل OWASP ZAP baseline على بيئة اختبار مهيأة بعد تزويد حسابات اختبار.
6. فحص Secrets في Git وArtifacts وLogs.
7. Backup/restore drill دوري، وليس مجرد وجود Backup.

## 8. ترتيب التنفيذ المقترح

1. مكتمل: عزل PHPUnit نهائيًا وتشغيل 147 اختبارًا و818 assertions بنجاح.
2. مكتمل: تحديث الاعتماديات المصابة؛ `composer audit` بلا تنبيهات.
3. مكتمل في الكود وCompose: Maintenance وOTP حسب البيئة و`APP_DEBUG=false` إجباريًا في Testing/Production. يبقى التحقق بعد كل نشر وبناء Cache.
4. منفذ للحدود عالية الخطورة: Authorization Matrix على Local؛ ما زالت التغطية الشاملة لكل Endpoint مطلوبة تدريجيًا.
5. مكتمل: معالجة SVG وMIME spoofing وعزل ملفات Private وتسريب 404 وSecurity Headers وCORS. التالي: سياسة سجلات API key.
6. مكتمل: فحص إعدادات الدومين بصورة سلبية وتشغيل ZAP Baseline محدود دون أي `FAIL`.
7. Load Test تدريجي بعد معرفة حدود الاستضافة والحصول على موافقة.

## 9. ما لم يتم بعد

- لم ينفذ Active Scan هجومي؛ المنفذ حتى الآن ZAP Baseline سلبي فقط، وهو المقصود لهذه البيئة المؤقتة.
- لم يتم تنفيذ Load/Stress Test.
- لم يتم استرجاع قاعدة Docker المحلية؛ الاسترجاع يحتاج موافقة، ويفضل أولًا إلى قاعدة جديدة للتحقق ثم الاستبدال.
- لم تنفذ بعد مصفوفة BOLA/Authorization الشاملة لكل Endpoint، ولا Malware scanning أوUpload fuzzing خارجي.

