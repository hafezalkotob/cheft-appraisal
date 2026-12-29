<?php

use App\Http\Middleware\RedirectRestrictedUser;
use Cheft\Appraisal\Http\DefinitionsController;
use Cheft\Appraisal\Http\EnsureAppraisalUser;
use Cheft\Appraisal\Http\IntakeController;
use Cheft\Appraisal\Http\IntakeMediaController;
use Cheft\Appraisal\Http\SettingsController;
use Cheft\Appraisal\Http\WithdrawalController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', RedirectRestrictedUser::class])->group(function () {
    Route::middleware(EnsureAppraisalUser::class)->prefix('appraisal-next')->name('appraisal.contracts.')->group(function () {
        require __DIR__.'/contracts.php';
    });
    Route::middleware(EnsureAppraisalUser::class)->prefix('appraisal-next')->name('appraisal.review.')->group(function () {
        require __DIR__.'/review.php';
    });
    Route::middleware(EnsureAppraisalUser::class)->prefix('appraisal-next')->name('appraisal.operations.')->group(function () {
        require __DIR__.'/visits.php';
        require __DIR__.'/custody.php';
        require __DIR__.'/charges.php';
        Route::post('/{case}/withdrawal', [WithdrawalController::class, 'request'])->whereNumber('case')->name('withdrawal.request');
        Route::post('/{case}/withdrawal/{withdrawal}', [WithdrawalController::class, 'review'])->whereNumber(['case', 'withdrawal'])->name('withdrawal.review');
    });
    Route::middleware(EnsureAppraisalUser::class)->prefix('appraisal-next')->name('appraisal.intake.')->group(function () {
        Route::get('/', [IntakeController::class, 'index'])->name('index');
        Route::get('/create', [IntakeController::class, 'create'])->name('create');
        Route::post('/', [IntakeController::class, 'store'])->middleware('throttle:10,60')->name('store');
        Route::get('/{case}', [IntakeController::class, 'show'])->whereNumber('case')->name('show');
        Route::delete('/{case}', [IntakeController::class, 'destroy'])->whereNumber('case')->middleware('can:appraisal.cases.delete')->name('destroy');
        Route::post('/{case}/draft', [IntakeController::class, 'save'])->whereNumber('case')->name('save');
        Route::post('/{case}/submit', [IntakeController::class, 'submit'])->whereNumber('case')->name('submit');
        Route::post('/{case}/act', [IntakeController::class, 'act'])->whereNumber('case')->name('act');
        Route::post('/{case}/tickets', [IntakeController::class, 'ticket'])->whereNumber('case')->middleware('throttle:30,1')->name('ticket');
        Route::post('/{case}/information/{information}', [IntakeController::class, 'reviewInformation'])->whereNumber(['case', 'information'])->name('information.review');
        Route::get('/{case}/images/{media}', [IntakeMediaController::class, 'show'])->whereNumber(['case', 'media'])->name('images.show');
    });
    Route::middleware(['can:panel.access'])->prefix('panel/appraisal')->name('panel.appraisal.')->group(function () {
        Route::prefix('definitions')->name('definitions.')->middleware('can:appraisal.definitions.view')->group(function () {
            Route::get('/', [DefinitionsController::class, 'index'])->name('index');
            Route::post('/fields', [DefinitionsController::class, 'storeField'])->middleware('can:appraisal.definitions.edit')->name('fields.store');
            Route::get('/fields/{field}', [DefinitionsController::class, 'field'])->whereNumber('field')->name('fields.show');
            Route::post('/fields/{field}', [DefinitionsController::class, 'saveField'])->whereNumber('field')->middleware('can:appraisal.definitions.edit')->name('fields.save');
            Route::delete('/fields/{field}', [DefinitionsController::class, 'deleteField'])->whereNumber('field')->middleware('can:appraisal.definitions.edit')->name('fields.delete');
            Route::post('/forms', [DefinitionsController::class, 'storeForm'])->middleware('can:appraisal.definitions.edit')->name('forms.store');
            Route::get('/forms/{form}', [DefinitionsController::class, 'form'])->whereNumber('form')->name('forms.show');
            Route::post('/forms/{form}', [DefinitionsController::class, 'saveForm'])->whereNumber('form')->middleware('can:appraisal.definitions.edit')->name('forms.save');
            Route::delete('/forms/{form}', [DefinitionsController::class, 'deleteForm'])->whereNumber('form')->middleware('can:appraisal.definitions.edit')->name('forms.delete');
            Route::post('/forms/{form}/clone', [DefinitionsController::class, 'cloneForm'])->whereNumber('form')->middleware('can:appraisal.definitions.edit')->name('forms.clone');
            Route::get('/forms/{form}/preview', [DefinitionsController::class, 'preview'])->whereNumber('form')->name('forms.preview');
            Route::post('/forms/{form}/preview', [DefinitionsController::class, 'preview'])->whereNumber('form')->middleware('throttle:30,1')->name('forms.preview.check');
        });
        Route::get('/categories', [SettingsController::class, 'categories'])->middleware('can:appraisal.settings')->name('categories');
        Route::post('/categories/{category?}', [SettingsController::class, 'categorySave'])->middleware('can:appraisal.settings')->name('categories.save');
        Route::delete('/categories/{category}', [SettingsController::class, 'categoryDelete'])->whereNumber('category')->middleware('can:appraisal.settings')->name('categories.delete');
        Route::post('/settings', [SettingsController::class, 'update'])->middleware('can:appraisal.settings')->name('settings');
    });
});
