<?php

use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CurrentUserController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\TaxRateController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

Route::middleware('auth')->group(function () {
    Route::get('/auth/me', CurrentUserController::class);

    // Every route that touches company data belongs in this group.
    Route::middleware('company')->prefix('companies/{company}')->group(function () {
        Route::get('/', [CompanyController::class, 'show']);
        Route::put('/', [CompanyController::class, 'update']);

        Route::apiResource('tax-rates', TaxRateController::class)->parameter('tax-rates', 'taxRate');
        Route::apiResource('customers', CustomerController::class);
        Route::apiResource('products', ProductController::class);
        Route::apiResource('products.stock-movements', StockMovementController::class)->only(['index', 'store']);
        Route::apiResource('invoices', InvoiceController::class);
        Route::post('invoices/{invoice}/duplicate', [InvoiceController::class, 'duplicate']);
        Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
        Route::get('stock', [StockController::class, 'index']);
    });
});
