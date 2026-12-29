<?php

use Cheft\Appraisal\Http\ChargePaymentController;
use Illuminate\Support\Facades\Route;

Route::get('/charges/{charge}/pay', [ChargePaymentController::class, 'show'])->whereNumber('charge')->name('payment.show');
Route::post('/charges/{charge}/pay', [ChargePaymentController::class, 'start'])->whereNumber('charge')->middleware('throttle:10,1')->name('payment.start');
Route::get('/payments/{order}/continue', [ChargePaymentController::class, 'continue'])->whereUuid('order')->name('payment.continue');
Route::get('/payments/{order}', [ChargePaymentController::class, 'result'])->whereUuid('order')->name('payment.result');
Route::post('/payments/{order}/check', [ChargePaymentController::class, 'check'])->whereUuid('order')->middleware('throttle:10,1')->name('payment.check');
Route::post('/{case}/financial/{order}', [ChargePaymentController::class, 'review'])->whereNumber('case')->whereNumber('order')->name('financial.review');
