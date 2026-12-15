# حذف واسترجاع حسابات الموهبة والعميل

## القاعدة العامة

- الحذف هو Soft Delete ولا يحذف السجلات من قاعدة البيانات.
- يعطل حساب المستخدم فورًا وتلغى جميع Access/Refresh Tokens وFCM Devices.
- يظل الحساب قابلًا للاسترجاع طوال مدة `trash.retention_days`، وقيمتها الافتراضية 30 يومًا.
- بعد انتهاء المدة يختفي الحساب من Trash ويحرر البريد وSocial Identity للتسجيل من جديد، مع الاحتفاظ بالتاريخ التشغيلي.

## شروط الحذف

### الموهبة

يمنع الحذف فقط عند وجود عرض `accepted` مرتبط بعنصر داخل طلب تعيين `completed`. تظل Talent Applications وHiring Request Items قابلة للقراءة كسجل تاريخي بعد حذف الحساب.

### العميل

يمنع الحذف عند وجود Workspace يملكها العميل أوMembership مرتبطة به، طالما أن مساحة العمل ما زالت ظاهرة أوقابلة للاسترجاع من Trash.

## Endpoints الحساب المحمي

```http
GET    /api/v1/talent/account/deletion-eligibility
DELETE /api/v1/talent/account

GET    /api/v1/client/account/deletion-eligibility
DELETE /api/v1/client/account
```

Body الحذف:

```json
{
  "confirmation": true
}
```

ينبغي أن يستخدم Frontend نتيجة `deletion-eligibility` لعرض سبب المنع قبل محاولة الحذف. حقل `blockers` يحتوي على رسالة مترجمة واحدة حسب `Accept-Language`، ويكون `null` عندما يكون الحذف متاحًا.

## Endpoints الاسترجاع العامة

```http
POST /api/v1/auth/{type}/account-restoration/send-otp
POST /api/v1/auth/{type}/account-restoration
```

`type` إما `talent` أو`client`.

طلب إرسال الرمز:

```json
{
  "email": "user@example.com"
}
```

طلب الاسترجاع:

```json
{
  "email": "user@example.com",
  "otp": "123456"
}
```

استجابة إرسال OTP موحدة ولا تكشف هل البريد موجود أوالحساب محذوف. بعد نجاح الاسترجاع يعود المستخدم إلى شاشة تسجيل الدخول ولا تعاد Tokens تلقائيًا.

## محاولة تسجيل الدخول أثناء المهلة

يرجع Password Login وSocial Login الحالة التالية للحساب المحذوف القابل للاسترجاع:

```json
{
  "success": false,
  "message": "This account is pending deletion and can still be restored.",
  "data": {
    "code": "account_pending_deletion",
    "restore_until": "2027-01-14T10:00:00+00:00"
  }
}
```

HTTP Status هو `423`، ويستخدمه Frontend لعرض مسار استرجاع الحساب بدل رسالة بيانات دخول غير صحيحة.
