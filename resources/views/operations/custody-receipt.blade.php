@extends('panel.layouts.panel')
@section('title', $receipt['receipt_no'])
@section('content')
<x-ui.page :title="($receipt['kind'] === 'receipt' ? 'رسید ورود اثر' : 'رسید خروج اثر').' — '.$tracking">
    <x-slot:actions><x-ui.button :href="route('appraisal.intake.show', ['case'=>$caseId])" variant="secondary">بازگشت به پرونده</x-ui.button></x-slot:actions>
    <section class="ui-detail-card">
        <dl class="ui-detail-list">
            <div class="ui-detail-item"><dt>شماره رسید</dt><dd><bdi>{{ $receipt['receipt_no'] }}</bdi></dd></div>
            <div class="ui-detail-item"><dt>زمان واقعی تحویل</dt><dd><time datetime="{{ $receipt['occurred_at'] }}">{{ app(\App\Support\DatePresenter::class)->dateTime(\Carbon\CarbonImmutable::parse($receipt['occurred_at'])) }}</time></dd></div>
            <div class="ui-detail-item"><dt>وضعیت مشاهده‌شده اثر</dt><dd>{{ $receipt['condition']['description'] }}</dd></div>
            <div class="ui-detail-item"><dt>مغایرت نیازمند پیگیری</dt><dd>{{ $receipt['condition']['has_discrepancy'] ? 'ثبت شده است' : 'بر اساس صورت وضعیت ثبت نشده است' }}</dd></div>
            @if($receipt['giver'])<div class="ui-detail-item"><dt>تحویل‌دهنده</dt><dd>{{ $receipt['giver']['name'] }} · {{ $receipt['giver']['reference'] }}</dd></div>@endif
            @if($receipt['receiver'])<div class="ui-detail-item"><dt>دریافت‌کننده</dt><dd>{{ $receipt['receiver']['name'] }} · {{ $receipt['receiver']['reference'] }}</dd></div>@endif
            @if($receipt['confirmation'])
                <div class="ui-detail-item"><dt>نحوه تأیید دریافت</dt><dd>{{ $receipt['confirmation']['method'] === 'signed_receipt' ? 'رسید امضاشده در بایگانی' : 'تحویل واقعی با امتناع از امضا و ثبت شاهد' }}</dd></div>
                <div class="ui-detail-item"><dt>مرجع سند</dt><dd>{{ $receipt['confirmation']['reference'] }}</dd></div>
                <div class="ui-detail-item"><dt>شرح تأیید</dt><dd>{{ $receipt['confirmation']['statement'] }}</dd></div>
            @else<div class="ui-detail-item"><dt>اطلاعات طرفین</dt><dd>اطلاعات هویتی و متن تأیید دریافت با سطح دسترسی شما نمایش داده نمی‌شود.</dd></div>@endif
        </dl>
    </section>
    <p>این صفحه نسخه خواندنی رسید ثبت‌شده است؛ مشاهده یا چاپ آن تغییری در وضعیت اثر ایجاد نمی‌کند.</p>
</x-ui.page>
@endsection
