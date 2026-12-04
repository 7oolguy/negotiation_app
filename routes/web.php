<?php

use App\Http\Controllers\AgreementEvidenceController;
use App\Http\Controllers\CollectionEvidenceController;
use App\Http\Controllers\LegalDocumentController;
use App\Http\Controllers\PaymentEvidenceController;
use App\Http\Controllers\SchoolStatementCsvController;
use App\Http\Controllers\SchoolStatementPdfController;
use App\Livewire\App\Debts\Index as StaffDebts;
use App\Livewire\App\Debts\Show as StaffDebt;
use App\Livewire\App\Legal\Cases\Show as JudicialCaseShow;
use App\Livewire\App\Painel;
use App\Livewire\App\Payments as StaffPayments;
use App\Livewire\App\Reports\ManagerReports;
use App\Livewire\App\Statements as StaffStatements;
use App\Livewire\Portal\Dashboard as PortalDashboard;
use App\Livewire\Portal\Debts\Index as PortalDebts;
use App\Livewire\Portal\Debts\Show as PortalDebt;
use App\Livewire\Portal\Statement as PortalStatement;
use Illuminate\Support\Facades\Route;

// No public landing page yet: send people to their own area (guests to the login).
Route::get('/', function () {
    $user = auth()->user();

    return redirect()->route(match (true) {
        $user === null => 'login',
        $user->isSchoolScoped() => 'portal.dashboard',
        default => 'app.dashboard',
    });
});

Route::middleware('auth')->group(function (): void {
    Route::get('/collection-actions/{collectionAction}/evidence', CollectionEvidenceController::class)
        ->name('collection-actions.evidence');

    Route::get('/agreements/{agreement}/evidence', AgreementEvidenceController::class)
        ->name('agreements.evidence');

    Route::get('/payments/{payment}/evidence', PaymentEvidenceController::class)
        ->name('payments.evidence');

    Route::get('/school-statements/{school}/{month}/csv', SchoolStatementCsvController::class)
        ->name('school-statements.csv');

    Route::get('/school-statements/{school}/{month}/pdf', SchoolStatementPdfController::class)
        ->name('school-statements.pdf');

    Route::get('/legal/serasa/{record}/evidence', [LegalDocumentController::class, 'serasaEvidence'])
        ->name('legal.serasa-evidence');

    Route::get('/legal/notices/{notice}/document', [LegalDocumentController::class, 'notice'])
        ->name('legal.notice-document');
});

// Custom web app (Fortify auth): every operational screen. Filament (/admin) is only the admin back-office (CRUD).
Route::middleware(['auth', 'area:staff'])->prefix('app')->name('app.')->group(function (): void {
    Route::get('/', Painel::class)->name('dashboard');
    Route::get('/casos', StaffDebts::class)->name('debts.index');
    Route::get('/casos/{debt}', StaffDebt::class)->name('debts.show');
    Route::get('/juridico/casos/{case}', JudicialCaseShow::class)->name('legal.cases.show');

    // Old addresses (bookmarks): the desks became the Painel and the Casos views.
    Route::redirect('/mesa', '/app/casos?visao=minha');
    Route::redirect('/juridico', '/app');
    Route::redirect('/juridico/casos', '/app/casos?etapa=judicial');
    Route::redirect('/dividas', '/app/casos');
    Route::get('/dividas/{debt}', fn (string $debt) => redirect("/app/casos/{$debt}", 301));

    Route::get('/pagamentos', StaffPayments::class)->name('payments');
    Route::get('/prestacao-de-contas', StaffStatements::class)->name('statements');
    Route::get('/relatorios', ManagerReports::class)->name('reports');
    Route::view('/conta', 'app.account')->name('account');
});

Route::middleware(['auth', 'area:portal'])->prefix('portal')->name('portal.')->group(function (): void {
    Route::get('/', PortalDashboard::class)->name('dashboard');
    Route::get('/dividas', PortalDebts::class)->name('debts.index');
    Route::get('/dividas/{debt}', PortalDebt::class)->name('debts.show');
    Route::get('/prestacao-de-contas', PortalStatement::class)->name('statement');
    Route::view('/conta', 'portal.account')->name('account');
});
