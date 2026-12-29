<?php

use Illuminate\Support\Arr;

return Arr::undot([
    'changed' => 'وضعیت یا پیش‌نیازهای عملیات تغییر کرده است؛ پرونده را تازه‌سازی کنید.', 'custody_recorded' => 'عملیات امانت اثر ثبت شد.',
    'phases.visit' => 'هماهنگی و بررسی حضوری', 'phases.custody' => 'تحویل و نگهداری اثر', 'phases.report' => 'گزارش کارشناسی',
    'decision_types.request_visit' => 'درخواست بازدید', 'decision_types.choose_ravi' => 'انتخاب تحویل به راوی', 'decision_types.choose_ravi_held' => 'استفاده از اثر در امانت راوی',
    'decision_types.choose_onsite' => 'انتخاب بازدید در محل متقاضی', 'decision_types.offer_quote' => 'ارائه پیشنهاد هزینه بازدید',
    'decision_types.accept_quote' => 'پذیرش پیشنهاد هزینه', 'decision_types.accept_included' => 'پذیرش بازدید با هزینه پوشش‌داده‌شده',
    'decision_types.revise_quote' => 'درخواست پیشنهاد تازه', 'decision_types.schedule_visit' => 'تعیین وقت بازدید', 'decision_types.perform_visit' => 'ثبت بررسی حضوری',
    'decision_types.withdrawal_accepted' => 'پذیرش انصراف', 'decision_types.withdrawal_declined' => 'نپذیرفتن انصراف',
    'recorded' => 'عملیات ثبت شد.', 'withdrawal' => 'بررسی انصراف', 'withdrawal_pending' => 'درخواست انصراف در حال بررسی است؛ اقدام اصلی متوقف است.',
    'decision' => 'تصمیم', 'decline_withdrawal' => 'نپذیرفتن انصراف و ادامه مرحله مبدأ', 'accept_withdrawal' => 'پذیرش انصراف و پایان خدمت',
    'reason' => 'دلیل', 'financial_plan' => 'تعیین تکلیف مالی', 'custody_plan' => 'تعیین تکلیف امانت اثر',
    'disposition_help' => 'برای پذیرش انصراف، وضعیت هزینه‌ها و مسئول پیگیری امانت را مشخص کنید. استرداد وجه و بازگرداندن اثر خودکار انجام نمی‌شوند.',
    'record_decision' => 'ثبت تصمیم', 'request_withdrawal' => 'درخواست انصراف از ادامه خدمت',
    'withdrawal_help' => 'ناظر درخواست شما و تعهدهای باز را بررسی می‌کند. تا تعیین تکلیف، سابقه و مرحله فعلی حفظ می‌شوند.',
    'steps.visit.method_selection' => 'انتخاب روش بازدید اثر', 'steps.custody.awaiting_receipt' => 'در انتظار تحویل اثر به راوی',
    'steps.visit.customer_quote' => 'بررسی امکان بازدید و آماده‌سازی پیشنهاد هزینه', 'steps.visit.customer_fee_due' => 'بررسی و پرداخت هزینه بازدید',
    'steps.visit.scheduling' => 'هماهنگی زمان بازدید', 'steps.visit.physical_review' => 'بررسی حضوری اثر', 'steps.report.draft' => 'در انتظار تهیه گزارش کارشناسی',
    'steps.withdrawal.review' => 'بررسی درخواست انصراف', 'steps.custody.return_coordination' => 'هماهنگی بازگرداندن اثر',
    'steps.custody.discrepancy_review' => 'رسیدگی به مغایرت امانت', 'steps.financial.reconciliation' => 'بررسی مستقل وضعیت مالی',
    'permissions.appraisal.cases.withdrawal.review' => 'بررسی و تصمیم درباره انصراف',
    'permissions.appraisal.visits.coordinate' => 'هماهنگی بازدید و پیشنهاد هزینه', 'permissions.appraisal.visits.quote.adjust' => 'تعدیل مستدل هزینه بازدید',
    'permissions.appraisal.custody.receive' => 'ثبت دریافت واقعی اثر', 'permissions.appraisal.custody.authorize_release' => 'صدور و لغو مجوز خروج اثر',
    'permissions.appraisal.custody.release' => 'ثبت تحویل و خروج واقعی اثر', 'permissions.appraisal.custody.discrepancy.manage' => 'رسیدگی اداری به مغایرت امانت',
    'permissions.appraisal.financial.reconcile' => 'بررسی مستقل مغایرت و تعهد مالی',
]);
