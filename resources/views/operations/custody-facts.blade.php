@php($timeHint = 'زمان محلی '.app(\App\Support\DatePresenter::class)->timezone().'؛ تاریخ میلادی و ساعت دقیق رویداد واقعی را وارد کنید.')
<fieldset class="ui-form-stack">
    <legend>مشخصات تحویل واقعی</legend>
    <x-ui.input type="datetime-local" step="1" name="occurred_at" :id="$factPrefix.'-occurred'" label="زمان واقعی تحویل" :hint="$timeHint" :value="$recover ? old('occurred_at', '') : ''" :old-input="false" required />
    <x-ui.input name="location" :id="$factPrefix.'-location'" :label="$incoming ? 'محل نگهداری اثر در راوی' : 'محل تحویل به دریافت‌کننده'" :value="$recover ? old('location', '') : ''" :old-input="false" maxlength="255" required />
    @if($incoming)<x-ui.input name="from_location" :id="$factPrefix.'-from'" label="مبدأ تحویل (اختیاری)" :value="$recover ? old('from_location', '') : ''" :old-input="false" maxlength="255" />@endif
    <x-ui.input name="giver[name]" :id="$factPrefix.'-giver-name'" label="نام تحویل‌دهنده واقعی" :value="$recover ? old('giver.name', '') : ''" :old-input="false" maxlength="150" required />
    <x-ui.input name="giver[reference]" :id="$factPrefix.'-giver-reference'" label="مرجع شناسایی تحویل‌دهنده" hint="مرجع احراز شخص در سند تحویل؛ از درج اطلاعات غیرضروری هویتی خودداری کنید." :value="$recover ? old('giver.reference', '') : ''" :old-input="false" maxlength="150" required />
    <x-ui.input name="receiver[name]" :id="$factPrefix.'-receiver-name'" label="نام دریافت‌کننده واقعی" :value="$recover ? old('receiver.name', '') : ''" :old-input="false" maxlength="150" required />
    <x-ui.input name="receiver[reference]" :id="$factPrefix.'-receiver-reference'" label="مرجع شناسایی دریافت‌کننده" :hint="$incoming ? 'مرجع شناسایی متصدی دریافت در سند تحویل.' : 'باید دقیقاً با دریافت‌کننده درج‌شده در مجوز خروج مطابقت داشته باشد.'" :value="$recover ? old('receiver.reference', '') : ''" :old-input="false" maxlength="150" required />
</fieldset>
<fieldset class="ui-form-stack">
    <legend>وضعیت اثر و تأیید دریافت</legend>
    <x-ui.textarea name="condition[description]" :id="$factPrefix.'-condition'" label="وضعیت مشاهده‌شده اثر و بسته‌بندی" hint="وضعیت واقعی، آثار آسیب و اقلام همراه را شرح دهید؛ هیچ عبارت سلامت از پیش تأیید نشده است." :value="$recover ? old('condition.description', '') : ''" :old-input="false" maxlength="10000" required />
    <x-ui.select name="condition[has_discrepancy]" :id="$factPrefix.'-has-discrepancy'" label="آیا مغایرت یا آسیب نیازمند پیگیری وجود دارد؟" required>
        <option value="">انتخاب کنید</option>
        <option value="0" @selected($recover && (string)old('condition.has_discrepancy') === '0')>خیر، بر اساس وضعیت ثبت‌شده</option>
        <option value="1" @selected($recover && (string)old('condition.has_discrepancy') === '1')>بله، رسیدگی مستقل لازم است</option>
    </x-ui.select>
    <x-ui.select name="confirmation[method]" :id="$factPrefix.'-confirmation-method'" label="نحوه ثبت تأیید دریافت" required>
        <option value="">انتخاب کنید</option>
        <option value="signed_receipt" @selected($recover && old('confirmation.method') === 'signed_receipt')>رسید امضاشده در بایگانی</option>
        @unless($incoming)<option value="witnessed_refusal" @selected($recover && old('confirmation.method') === 'witnessed_refusal')>تحویل واقعی با امتناع از امضا و ثبت شاهد</option>@endunless
    </x-ui.select>
    <x-ui.input name="confirmation[reference]" :id="$factPrefix.'-confirmation-reference'" label="مرجع سند تأیید یا صورت‌جلسه شاهد" :value="$recover ? old('confirmation.reference', '') : ''" :old-input="false" maxlength="255" required />
    <x-ui.textarea name="confirmation[statement]" :id="$factPrefix.'-confirmation-statement'" label="متن تأیید واقعی دریافت یا شرح امتناع و شاهد" :value="$recover ? old('confirmation.statement', '') : ''" :old-input="false" maxlength="10000" required />
    <x-ui.input type="datetime-local" step="1" name="confirmation[confirmed_at]" :id="$factPrefix.'-confirmed'" label="زمان ثبت تأیید دریافت" :hint="$timeHint" :value="$recover ? old('confirmation.confirmed_at', '') : ''" :old-input="false" required />
    <x-ui.select name="discrepancy_assignee_id" :id="$factPrefix.'-discrepancy-assignee'" label="مسئول رسیدگی به مغایرت" hint="اگر وجود مغایرت را انتخاب کردید، مسئول و شرح مغایرت را مشخص کنید.">
        <option value="">انتخاب کنید</option>
        @foreach($custody['reviewers'] as $candidate)<option value="{{ $candidate['id'] }}" @selected($recover && (string)old('discrepancy_assignee_id') === (string)$candidate['id'])>{{ $candidate['label'] }}</option>@endforeach
    </x-ui.select>
    @if($custody['reviewers'] === [])<p class="field-hint">مسئول مجاز رسیدگی تعریف نشده است؛ برای ثبت تحویل همراه مغایرت، مسئول دارای دسترسی باید تعیین شود.</p>@endif
    <x-ui.textarea name="discrepancy_description" :id="$factPrefix.'-discrepancy-description'" label="شرح مغایرت برای پیگیری" :value="$recover ? old('discrepancy_description', '') : ''" :old-input="false" maxlength="10000" />
</fieldset>
