<?php

use App\Http\Controllers\AgreementEvidenceController;
use App\Http\Controllers\CollectionEvidenceController;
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
