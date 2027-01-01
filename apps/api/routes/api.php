<?php

use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\CurrentUserController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DebitNoteController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceCorrectionController;
use App\Http\Controllers\InvoicePdfController;
use App\Http\Controllers\MyInvoisConnectionController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockMovementController;
use App\Http\Controllers\TaxRateController;
use App\Http\Controllers\UnprintableTextController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

// The limits are in AppServiceProvider.
Route::post('/auth/login', [SessionController::class, 'store'])->middleware('throttle:login');
Route::post('/auth/forgot-password', [PasswordResetController::class, 'sendLink'])->middleware('throttle:forgot-password');
Route::post('/auth/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:10,1,reset-password');

Route::middleware('auth')->group(function () {
    Route::post('/auth/logout', [SessionController::class, 'destroy']);
    Route::get('/auth/me', CurrentUserController::class);

    // Every route that touches company data belongs in this group.
    Route::middleware('company')->prefix('companies/{company}')->group(function () {
        Route::get('/', [CompanyController::class, 'show']);
        Route::put('/', [CompanyController::class, 'update']);
        Route::get('dashboard', DashboardController::class);

        Route::apiResource('tax-rates', TaxRateController::class)->parameter('tax-rates', 'taxRate');
        Route::apiResource('customers', CustomerController::class);
        // Limited in CheckTin, because LHDN counts the checks of all users together.
        Route::post('customers/{customer}/check-tin', [CustomerController::class, 'checkTin']);
        Route::apiResource('products', ProductController::class);
        Route::apiResource('products.stock-movements', StockMovementController::class)->only(['index', 'store']);
        Route::apiResource('invoices', InvoiceController::class);
        Route::post('invoices/{invoice}/duplicate', [InvoiceController::class, 'duplicate']);
        Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue']);
        Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])->middleware('throttle:30,1,send-document');
        // LHDN asks for a few seconds between checks. The name keeps this limit apart from the others.
        Route::post('invoices/{invoice}/check', [InvoiceController::class, 'check'])->middleware('throttle:12,1,check-validation');
        // LHDN recommends at most 12 a minute.
        Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->middleware('throttle:10,1,cancel-invoice');
        // The page asks again after each change, and nothing is saved.
        Route::post('invoices/{invoice}/correction/preview', [InvoiceCorrectionController::class, 'preview'])->middleware('throttle:60,1,preview-correction');
        Route::post('invoices/{invoice}/correction', [InvoiceCorrectionController::class, 'store'])->middleware('throttle:10,1,correct-invoice');
        Route::get('invoices/{invoice}/unprintable-text', UnprintableTextController::class);
        Route::get('invoices/{invoice}/pdf', [InvoicePdfController::class, 'invoice']);
        Route::post('invoices/{invoice}/payments', [PaymentController::class, 'store']);
        Route::post('invoices/{invoice}/payments/{payment}/void', [PaymentController::class, 'void']);
        Route::post('invoices/{invoice}/credit-notes/preview', [CreditNoteController::class, 'preview'])->middleware('throttle:60,1,preview-credit-note');
        Route::post('invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store']);
        Route::get('credit-notes/{creditNote}', [CreditNoteController::class, 'show']);
        Route::get('credit-notes/{creditNote}/pdf', [InvoicePdfController::class, 'creditNote']);
        // LHDN counts the requests for invoices and notes together, so they share their limits.
        Route::post('credit-notes/{creditNote}/send', [CreditNoteController::class, 'send'])->middleware('throttle:30,1,send-document');
        Route::post('credit-notes/{creditNote}/check', [CreditNoteController::class, 'check'])->middleware('throttle:12,1,check-validation');
        Route::post('credit-notes/{creditNote}/cancel', [CreditNoteController::class, 'cancel'])->middleware('throttle:10,1,cancel-invoice');
        Route::post('invoices/{invoice}/debit-notes/preview', [DebitNoteController::class, 'preview'])->middleware('throttle:60,1,preview-debit-note');
        Route::post('invoices/{invoice}/debit-notes', [DebitNoteController::class, 'store']);
        Route::get('debit-notes/{debitNote}', [DebitNoteController::class, 'show']);
        Route::get('debit-notes/{debitNote}/pdf', [InvoicePdfController::class, 'debitNote']);
        // LHDN counts the requests for invoices and notes together, so they share their limits.
        Route::post('debit-notes/{debitNote}/send', [DebitNoteController::class, 'send'])->middleware('throttle:30,1,send-document');
        Route::post('debit-notes/{debitNote}/check', [DebitNoteController::class, 'check'])->middleware('throttle:12,1,check-validation');
        Route::post('debit-notes/{debitNote}/cancel', [DebitNoteController::class, 'cancel'])->middleware('throttle:10,1,cancel-invoice');
        Route::get('stock', [StockController::class, 'index']);

        Route::get('myinvois-connection', [MyInvoisConnectionController::class, 'show']);
        // Each try is two logins, and LHDN allows 12 a minute.
        Route::put('myinvois-connection', [MyInvoisConnectionController::class, 'update'])->middleware('throttle:5,1');
        Route::delete('myinvois-connection', [MyInvoisConnectionController::class, 'destroy']);
    });
});
