<?php

use App\Http\Controllers\IncidentController;
use Illuminate\Support\Facades\Route;

Route::controller(IncidentController::class)->group(function () {
    Route::get('/', 'index')->name('incidents.index');
    Route::post('/incidents', 'store')->name('incidents.store');
    Route::get('/incidents/{incident}', 'show')->name('incidents.show');
    Route::patch('/incidents/{incident}', 'update')->name('incidents.update');
    Route::post('/incidents/{incident}/evidence', 'storeEvidence')->name('evidence.store');
    Route::get('/incidents/{incident}/import', 'importForm')->name('import.form');
    Route::post('/incidents/{incident}/import/preview', 'importPreview')->name('import.preview');
    Route::post('/incidents/{incident}/import', 'importStore')->name('import.store');
    Route::post('/incidents/{incident}/hypotheses', 'storeHypothesis')->name('hypotheses.store');
    Route::patch('/hypotheses/{hypothesis}', 'updateHypothesis')->name('hypotheses.update');
    Route::post('/incidents/{incident}/factors', 'storeFactor')->name('factors.store');
    Route::delete('/factors/{factor}', 'destroyFactor')->name('factors.destroy');
    Route::post('/incidents/{incident}/actions', 'storeAction')->name('actions.store');
    Route::patch('/actions/{action}', 'updateAction')->name('actions.update');
    Route::get('/incidents/{incident}/export/customer-update.md', 'exportCustomer')->name('export.customer');
    Route::get('/incidents/{incident}/export/postmortem.md', 'exportPostmortem')->name('export.postmortem');
    Route::get('/incidents/{incident}/export/incident.json', 'exportJson')->name('export.json');
});
