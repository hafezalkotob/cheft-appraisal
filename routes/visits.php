<?php

use Cheft\Appraisal\Http\VisitController;
use Illuminate\Support\Facades\Route;

Route::post('/{case}/visit', [VisitController::class, 'act'])->whereNumber('case')->name('visit.act');
