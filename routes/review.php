<?php

use Cheft\Appraisal\Http\ReviewController;
use Illuminate\Support\Facades\Route;

Route::post('/{case}/reports', [ReviewController::class, 'reportSave'])->whereNumber('case')->name('reports.save');
Route::post('/{case}/reports/{report}/code', [ReviewController::class, 'reportCode'])->whereNumber(['case', 'report'])->middleware('throttle:5,1')->name('reports.code');
Route::post('/{case}/reports/{report}/sign', [ReviewController::class, 'reportSign'])->whereNumber(['case', 'report'])->middleware('throttle:10,1')->name('reports.sign');
Route::post('/{case}/review', [ReviewController::class, 'act'])->whereNumber('case')->name('act');
Route::post('/{case}/commissions', [ReviewController::class, 'commissionCreate'])->whereNumber('case')->name('commissions.create');
Route::post('/{case}/commissions/{commission}/minutes', [ReviewController::class, 'minutesSave'])->whereNumber(['case', 'commission'])->name('minutes.save');
Route::post('/{case}/commissions/{commission}/minutes/{minutes}/code', [ReviewController::class, 'minutesCode'])->whereNumber(['case', 'commission', 'minutes'])->middleware('throttle:5,1')->name('minutes.code');
Route::post('/{case}/commissions/{commission}/minutes/{minutes}/sign', [ReviewController::class, 'minutesSign'])->whereNumber(['case', 'commission', 'minutes'])->middleware('throttle:10,1')->name('minutes.sign');
Route::get('/{case}/certificates/{certificate}', [ReviewController::class, 'certificate'])->whereNumber(['case', 'certificate'])->name('certificate');
