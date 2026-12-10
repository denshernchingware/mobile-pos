<?php

use App\Http\Controllers\PeriodReportController;
use App\Http\Controllers\SaleReceiptController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/reports/period.pdf', PeriodReportController::class)->name('pos.reports.period');
Route::get('/admin/sales/{sale}/receipt.pdf', SaleReceiptController::class)->whereNumber('sale')->name('pos.sales.receipt');

Route::get('/', function () {
    return view('welcome');
});
