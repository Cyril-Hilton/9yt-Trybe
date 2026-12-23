<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Localization\LanguageController;
Route::post('/language',[LanguageController::class,'update'])->name('language.update');
Route::post('/language/dismiss',[LanguageController::class,'dismiss'])->name('language.dismiss');
Route::get('/language/suggestion',[LanguageController::class,'suggestion'])->name('language.suggestion');
Route::get('/language/country',[LanguageController::class,'country'])->middleware('throttle:30,1')->name('language.country');
