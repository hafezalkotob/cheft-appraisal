<?php

use Cheft\Appraisal\Http\CustodyController;
use Illuminate\Support\Facades\Route;

// Required inside the authenticated appraisal-next / appraisal.operations. group.
Route::post('/{case}/custody/receive', [CustodyController::class, 'receive'])->whereNumber('case')->name('custody.receive');
Route::post('/{case}/custody/{session}/authorize', [CustodyController::class, 'authorizeRelease'])->whereNumber(['case', 'session'])->name('custody.authorize');
Route::post('/{case}/custody/{session}/authorizations/{authorization}/revoke', [CustodyController::class, 'revokeRelease'])->whereNumber(['case', 'session', 'authorization'])->name('custody.revoke');
Route::post('/{case}/custody/{session}/authorizations/{authorization}/release', [CustodyController::class, 'release'])->whereNumber(['case', 'session', 'authorization'])->name('custody.release');
Route::post('/{case}/custody/{session}/discrepancies', [CustodyController::class, 'openDiscrepancy'])->whereNumber(['case', 'session'])->name('custody.discrepancies.open');
Route::post('/{case}/custody/{session}/discrepancies/{discrepancy}/resolve', [CustodyController::class, 'resolveDiscrepancy'])->whereNumber(['case', 'session', 'discrepancy'])->name('custody.discrepancies.resolve');
Route::get('/{case}/custody/{session}/receipts/{movement}', [CustodyController::class, 'receipt'])->whereNumber(['case', 'session', 'movement'])->name('custody.receipt');
