# قرارداد پیاده‌سازی فرم ساده

> آرشیو طراحی؛ این متن ممکن است تصمیم‌ها و ساختارهای کنارگذاشته‌شده را شرح دهد. مرجع رفتار فعلی، [مستندات جاری ماژول](../workflow.fa.md) است. دستورهای اجراییِ متن، مربوط به زمان نگارش آن هستند.

دامنه: حذف FieldVersion/FormVersion و نسخه‌بندی دستی فرم/فیلد؛ گردش و اسناد امضاشده مستقل باقی می‌مانند. فقط روی `work/appraisal-simple-forms-stage` کار می‌شود. هیچ تغییر مستقیم در vendor یا سورس مستقل تا انتقال کنترل‌شده انجام نشود.

## داده

- Field: id, code ثابت/unique، label,type,unit,description,options JSON,validation JSON,active,deleted_at,timestamps.
- Form: id,code ثابت/unique,title,scope applicant/expert,description,active,deleted_at,timestamps. scope پس از ساخت ثابت است.
- FormField: id,form_id,field_id,required,position,presentation JSON(help/placeholder),timestamps؛ unique(form_id,field_id). input_key در اجرا از Field.code گرفته می‌شود.
- CategoryForm pivot: category_id,form_id,scope؛ unique(category_id,scope). هر دسته برای هر کاربرد یک فرم دارد؛ یک فرم چند دسته را پوشش می‌دهد. انتخاب دسته در ذخیرهٔ فرم، اتصال قبلی همان کاربرد را جایگزین می‌کند.
- CategoryRecord: name,slug unique,active,deleted_at؛ forms() belongsToMany با pivot scope؛ activeForm(scope): ?Form.
- FormAnswer: field_id، applicant_submission_id یا report_version_id (دقیقاً یکی)، input_key، value JSON، label,type,unit,description,options JSON,validation JSON,required,position,presentation JSON,timestamps. این ردیف مشخصات پاسخ همان درخواست را نگه می‌دارد، تاریخچهٔ فرم/فیلد نیست.
- case applicant_form_id/expert_form_id؛ submission/mission/report: form_id. ستون‌ها و جدول‌های *_form_version_id/field_versions/form_versions و schema_snapshot فرم/JSON answers از submission/report حذف می‌شوند.

## API تعریف‌ها (مسئول agent definitions)

- DefinitionEditor::createField(int actorId,string code,array data): Field
- saveField(int fieldId,int actorId,string editToken,array data): Field؛ deleteField(fieldId,actorId).
- createForm(int actorId,string scope,string title,array categoryIds=[],?string code=null): Form
- saveForm(int formId,int actorId,string editToken,array data,array rows): Form. data: title,description,active,category_ids؛ rows: field_id,required,position,presentation. کد و scope تغییر نمی‌کنند.
- cloneForm(formId,actorId): Form مستقل با code جدید و بدون اتصال دسته تا انتخاب صریح؛ deleteForm(formId,actorId).
- fieldToken(Field), formToken(Form), preview(Form): array.
- FormSchema::forForm(Form): array شامل form_id,scope,fields؛ هر field شامل field_id,input_key,label,type,unit,description,options,validation,required,position,presentation است.
- FormSchema::token(array schema): string؛ answers(array schema,array values,bool complete): array مانند اعتبارسنج قبلی.
- FormSchema::rows فقط field_id (بدون نسخه/input_key) می‌گیرد. FormSchema::definition شامل description و active نیز باشد.
- DefinitionPublisher فقط انتشار workflow را نگه می‌دارد؛ publishField/publishForm/activateForm حذف شوند.

## API پاسخ و اجرا (مسئول root)

- Forms/AnswerStore::save(ApplicantSubmission|ReportVersion owner,array schema,array values) ردیف‌های پاسخ را ذخیره می‌کند؛ owner باید draft و قفل‌شده باشد.
- AnswerStore::values(owner): array از input_key به مقدار؛ AnswerStore::schema(owner): array از مشخصات ردیف‌های ذخیره‌شده.
- concern HasFormAnswers دسترسی خواندنی ->answers و ->answer_schema را فراهم می‌کند؛ JSON answers/schema_snapshot در owner وجود ندارد.
- پیش‌نویس از FormSchema::forForm فرم جاری خوانده می‌شود؛ پاسخ نهایی از AnswerStore. ویرایش بانک پاسخ‌های قبلی را تغییر نمی‌دهد.
- ورودی ذخیرهٔ پیش‌نویس متقاضی و گزارش کارشناس form_token اجباری است و با token تعریف نمایش‌داده‌شده مقایسه می‌شود؛ تغییر واحد بین بازکردن فرم و ذخیره، خطای بازخوانی می‌دهد. از واحد ارسالی کاربر استفاده نمی‌شود.
- DTO متقاضی و گزارش: schema,answers,form_token؛ templateها hidden form_token اضافه کنند. تصاویر با همان input_key و private media نگهداری می‌شوند.

## UI (مسئول agent UI)

صفحات جدا بانک و فرم‌ها در همان مسیر definitions: دو تب/لینک روشن با query tab=fields/forms. ساخت/ویرایش مستقیم و ذخیره، بدون انتشار/فعال‌سازی/نسخه. وضعیت active در ذخیره تنظیم می‌شود. انتخاب چند دسته با راهنمای جایگزینی اتصال موجود. حذف بانک/فرم و حذف ردیف با تأیید مشترک. اسلاگ دسته و انتخاب کارشناسان با مجوزهای هسته. حفظ مجوزهای definitions.view/edit؛ مجوزهای publish/activate فقط برای عملیات workflow باقی می‌مانند و در فرم‌ساز نمایش ندارند.

Agent UI مالک DefinitionsController, SettingsController، views/definitions، views/categories و draft/details فرم متقاضی و report.blade مربوط به نمایش پاسخ، assets definition-forms.js، lang definitions/flow/intake/review لازم است. agent definitions مالک Models/Next/{Field,Form,FormField,CategoryRecord,FieldVersion,FormVersion} و Forms/{DefinitionEditor,FormSchema} و Workflow/DefinitionPublisher است. Root مالک schema/migration و سایر runtime/modelها است. agent tests مالک tests فقط است.
