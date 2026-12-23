<?php
use Illuminate\Support\Facades\Route;
Route::get('/outreach/unsubscribe/{prospect}', [\App\Http\Controllers\Public\OutreachOptOutController::class, 'show'])->middleware('signed')->name('outreach.unsubscribe');
Route::post('/outreach/unsubscribe/{prospect}', [\App\Http\Controllers\Public\OutreachOptOutController::class, 'update'])->middleware('signed')->name('outreach.unsubscribe.confirm');
