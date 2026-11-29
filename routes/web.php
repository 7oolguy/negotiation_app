<?php

use App\Http\Controllers\AgreementEvidenceController;
use App\Http\Controllers\CollectionEvidenceController;
use App\Http\Controllers\PaymentWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/collection-actions/{collectionAction}/evidence', CollectionEvidenceController::class)
        ->name('collection-actions.evidence');

    Route::get('/agreements/{agreement}/evidence', AgreementEvidenceController::class)
        ->name('agreements.evidence');
});

// PSP notifications: no session/CSRF (excluded in bootstrap/app.php), signature checked by the adapter.
Route::post('/webhooks/payments/{provider}', PaymentWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.payments');
