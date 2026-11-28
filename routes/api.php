<?php

use App\Http\Controllers\CspReportController;
use App\Http\Controllers\OrderPrintController;
use App\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

// SumUp webhook ("return_url" of each checkout): POST /api/payments/sumup.
Route::post('/payments/sumup', [PaymentController::class, 'webhook'])->middleware('throttle:120,1')->name('payments.sumup.webhook');

Route::prefix('printing')->middleware('throttle:120,1')->group(function () {
    Route::post('/claim', [OrderPrintController::class, 'claim']);
    Route::post('/jobs/{job}/acknowledge', [OrderPrintController::class, 'acknowledge'])->whereNumber('job');
});

// Content-Security-Policy violation reports (browsers send them without session nor CSRF token).
Route::post('/csp-report', [CspReportController::class, 'store'])->middleware('throttle:30,1')->name('csp.report');
