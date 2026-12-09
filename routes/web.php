<?php

use App\Http\Controllers\IncidentController;
use Illuminate\Support\Facades\Route;

Route::get('/', [IncidentController::class, 'index'])->name('incidents.index');
Route::post('/incidents', [IncidentController::class, 'store'])->name('incidents.store');
Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->name('incidents.show');
Route::patch('/incidents/{incident}', [IncidentController::class, 'update'])->name('incidents.update');
Route::post('/incidents/{incident}/evidence', [IncidentController::class, 'storeEvidence'])->name('evidence.store');
Route::post('/incidents/{incident}/hypotheses', [IncidentController::class, 'storeHypothesis'])->name('hypotheses.store');
Route::patch('/hypotheses/{hypothesis}', [IncidentController::class, 'updateHypothesis'])->name('hypotheses.update');
Route::get('/incidents/{incident}/export/customer-update.md', [IncidentController::class, 'exportCustomer'])->name('export.customer');
Route::get('/incidents/{incident}/export/postmortem.md', [IncidentController::class, 'exportPostmortem'])->name('export.postmortem');
