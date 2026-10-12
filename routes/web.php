<?php

use Illuminate\Support\Facades\Route;
use Cheft\Appraisal\Http\PortalController;
use Cheft\Appraisal\Http\StaffController;
use Cheft\Appraisal\Http\MediaController;
use Cheft\Appraisal\Http\SettingsController;
use Cheft\Appraisal\Http\ApplicantSession;
use Cheft\Appraisal\Http\CorrespondenceController;
use Cheft\Appraisal\Http\TrashController;

Route::middleware('web')->group(function () {
    Route::prefix('appraisal')->name('appraisal.')->group(function () {
        Route::middleware(ApplicantSession::class)->group(function () {
            Route::get('/', [PortalController::class, 'index'])->name('index');
            Route::post('/cases', [PortalController::class, 'create'])->middleware('throttle:10,60')->name('create');
            Route::get('/cases/{case}', [PortalController::class, 'show'])->name('show');
            Route::post('/cases/{case}', [PortalController::class, 'save'])->name('save');
            Route::post('/cases/{case}/response', [PortalController::class, 'respond'])->name('respond');
            Route::post('/cases/{case}/images', [MediaController::class, 'upload'])->middleware('throttle:30,1')->name('upload');
            Route::get('/images/{media}', [MediaController::class, 'show'])->name('media');
            Route::delete('/images/{media}', [MediaController::class, 'delete'])->name('media.delete');
            Route::post('/images/{media}/primary', [MediaController::class, 'primary'])->name('media.primary');
            Route::post('/images/{media}/position', [MediaController::class, 'position'])->name('media.position');
            Route::post('/cases/{case}/correspondences', [CorrespondenceController::class, 'applicant',])->middleware('throttle:10,1')->name('correspondences.store');
            Route::get('/correspondence-files/{file}', [CorrespondenceController::class, 'download',])->name('correspondence-files.download');
            Route::delete('/cases/{case}', [TrashController::class, 'applicantDelete',])->name('trash');
        });
    });
    Route::middleware(['auth', \App\Http\Middleware\RedirectRestrictedUser::class, 'can:panel.access'])
        ->prefix('panel/appraisal')->name('panel.appraisal.')->group(function () {
            Route::get('/', [StaffController::class, 'index'])->middleware('can:appraisal.view')->name('index');
            Route::get('/assets', [StaffController::class, 'assets'])->middleware('can:appraisal.assets')->name('assets');
            Route::get('/assets/{asset}', [StaffController::class, 'asset'])->middleware('can:appraisal.assets')->name('asset');
            Route::get('/messages', [StaffController::class, 'messages'])->middleware('can:appraisal.settings')->name('messages');
            Route::post('/messages/{message}/retry', [StaffController::class, 'retry'])->middleware(['can:appraisal.settings','throttle:10,1'])->name('messages.retry');
            Route::post('/settings', [SettingsController::class, 'update'])->middleware('can:appraisal.settings')->name('settings');
            Route::get('/images/{media}', [MediaController::class, 'show'])->name('media');
            Route::get('/cases/{case}', [StaffController::class, 'show'])->middleware('can:appraisal.view')->name('show');
            Route::post('/cases/{case}/assign', [StaffController::class, 'assign'])->middleware('can:appraisal.manage')->name('assign');
            Route::post('/cases/{case}/review', [StaffController::class, 'review'])->middleware('can:appraisal.review')->name('review');
            Route::post('/cases/{case}/information', [StaffController::class, 'information'])->middleware('can:appraisal.review')->name('information');
            Route::post('/cases/{case}/signature', [StaffController::class, 'signature'])->middleware(['can:appraisal.review','throttle:5,1'])->name('signature');
            Route::get('/cases/{case}/confirm', [StaffController::class, 'confirm'])->middleware('can:appraisal.review')->name('confirm');
            Route::post('/cases/{case}/finalize', [StaffController::class, 'finalize'])->middleware(['can:appraisal.review','throttle:10,1'])->name('finalize');
            Route::post('/cases/{case}/reopen', [StaffController::class, 'reopen'])->middleware('can:appraisal.manage')->name('reopen');
            Route::post('/cases/{case}/asset', [StaffController::class, 'enterAsset'])->middleware('can:appraisal.assets')->name('enter-asset');
            Route::post('/cases/{case}/correspondences', [CorrespondenceController::class, 'expert',])->middleware(['can:appraisal.review','throttle:10,1',])->name('correspondences.store');
            Route::get('/correspondence-files/{file}', [CorrespondenceController::class, 'download',])->middleware('can:appraisal.view')->name('correspondence-files.download');
            Route::get('/trash', [TrashController::class, 'index',])->name('trash.index');
            Route::delete('/cases/{case}', [TrashController::class, 'staffDelete',])->middleware('can:appraisal.delete')->name('trash');
            Route::post('/trash/{case}/restore', [TrashController::class, 'restore',])->withTrashed()->middleware('can:appraisal.restore')->name('trash.restore');
            Route::delete('/trash/{case}', [TrashController::class, 'forceDelete',])->withTrashed()->middleware(['can:appraisal.force-delete', 'throttle:5,1',])->name('trash.force-delete');
        });
});
