<?php

use Cheft\Appraisal\Http\ContractController;
use Illuminate\Support\Facades\Route;

Route::post('/{case}/services', [ContractController::class, 'requestService'])->whereNumber('case')->name('services.request');
Route::post('/{case}/contracts', [ContractController::class, 'save'])->whereNumber('case')->name('save');
Route::post('/{case}/contracts/{contract}/capacity', [ContractController::class, 'capacity'])->whereNumber(['case', 'contract'])->name('capacity');
Route::post('/{case}/contracts/{contract}/offer', [ContractController::class, 'offer'])->whereNumber(['case', 'contract'])->name('offer');
Route::post('/{case}/contracts/{contract}/revise', [ContractController::class, 'revise'])->whereNumber(['case', 'contract'])->name('revise');
Route::post('/{case}/contracts/{contract}/code', [ContractController::class, 'code'])->whereNumber(['case', 'contract'])->middleware('throttle:5,1')->name('code');
Route::post('/{case}/contracts/{contract}/sign', [ContractController::class, 'sign'])->whereNumber(['case', 'contract'])->middleware('throttle:10,1')->name('sign');
