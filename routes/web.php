<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DiAnalyzerController;

Route::get('/', function () {
    return view('welcome');
});


Route::prefix('di-analyzer')->name('di-analyzer.')->group(function () {
    Route::get('/', [DiAnalyzerController::class, 'index'])->name('index');
    Route::post('/scan', [DiAnalyzerController::class, 'scan'])->name('scan');
    Route::post('/export', [DiAnalyzerController::class, 'export'])->name('export');
});
