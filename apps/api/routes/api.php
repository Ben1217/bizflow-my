<?php

use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\CurrentUserController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceCorrectionController;
use App\Http\Controllers\InvoicePdfController;
use App\Http\Controllers\MyInvoisConnectionController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\TaxRateController;
use App\Http\Controllers\UnprintableTextController;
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
        // Limited in CheckTin, because LHDN counts the checks of all users together.
        Route::post('customers/{customer}/check-tin', [CustomerController::class, 'checkTin']);
        Route::apiResource('products', ProductController::class);
        Route::apiResource('products.stock-movements', StockMovementController::class)->only(['index', 'store']);
        Route::apiResource('invoices', InvoiceController::class);
        Route::post('invoices/{invoice}/duplicate', [InvoiceController::class, 'duplicate']);
        Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
        Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])->middleware('throttle:30,1');
        // LHDN asks for a few seconds between checks. The name keeps this limit apart from the others.
        Route::post('invoices/{invoice}/check', [InvoiceController::class, 'check'])->middleware('throttle:12,1,check-validation');
        // LHDN recommends at most 12 a minute.
        Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->middleware('throttle:10,1,cancel-invoice');
        // The page asks again after each change, and nothing is saved.
        Route::post('invoices/{invoice}/correction/preview', [InvoiceCorrectionController::class, 'preview'])->middleware('throttle:60,1,preview-correction');
        Route::post('invoices/{invoice}/correction', [InvoiceCorrectionController::class, 'store'])->middleware('throttle:10,1,correct-invoice');
        Route::get('invoices/{invoice}/unprintable-text', UnprintableTextController::class);
        Route::get('invoices/{invoice}/pdf', InvoicePdfController::class);
        Route::post('invoices/{invoice}/payments', [PaymentController::class, 'store']);
        Route::post('invoices/{invoice}/payments/{payment}/void', [PaymentController::class, 'void']);
        Route::post('invoices/{invoice}/credit-notes/preview', [CreditNoteController::class, 'preview'])->middleware('throttle:60,1,preview-credit-note');
        Route::post('invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store']);
        Route::get('credit-notes/{creditNote}', [CreditNoteController::class, 'show']);
        Route::post('credit-notes/{creditNote}/cancel', [CreditNoteController::class, 'cancel']);
        Route::get('stock', [StockController::class, 'index']);

        Route::get('myinvois-connection', [MyInvoisConnectionController::class, 'show']);
        // Each try is two logins, and LHDN allows 12 a minute.
        Route::put('myinvois-connection', [MyInvoisConnectionController::class, 'update'])->middleware('throttle:5,1');
        Route::delete('myinvois-connection', [MyInvoisConnectionController::class, 'destroy']);
    });
});
