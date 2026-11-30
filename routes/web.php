<?php

use App\Http\Controllers\AgreementEvidenceController;
use App\Http\Controllers\CollectionEvidenceController;
use App\Http\Controllers\CommissionInvoiceCsvController;
use App\Http\Controllers\CommissionInvoicePdfController;
use App\Http\Controllers\ExternalPaymentEvidenceController;
use App\Http\Controllers\LegalDocumentController;
use App\Http\Controllers\PayerPaymentController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\SchoolStatementCsvController;
use App\Http\Controllers\SchoolStatementPdfController;
use App\Http\Controllers\StaffHomeController;
use App\Http\Controllers\TourSeenController;
use App\Livewire\App\CollectorDesk;
use App\Livewire\App\Debts\Index as StaffDebts;
use App\Livewire\App\Debts\Show as StaffDebt;
use App\Livewire\App\Finance\Attributions as FinanceAttributions;
use App\Livewire\App\Finance\Commissions as FinanceCommissions;
use App\Livewire\App\Finance\ExternalPayments as FinanceExternalPayments;
use App\Livewire\App\Finance\Invoices\Index as FinanceInvoices;
use App\Livewire\App\Finance\Invoices\Show as FinanceInvoice;
use App\Livewire\App\Legal\Cases\Index as JudicialCases;
use App\Livewire\App\Legal\Cases\Show as JudicialCaseShow;
use App\Livewire\App\Legal\Desk as LegalDesk;
use App\Livewire\App\Reports\ManagerReports;
use App\Livewire\Portal\Dashboard as PortalDashboard;
use App\Livewire\Portal\Debts\Index as PortalDebts;
use App\Livewire\Portal\Debts\Show as PortalDebt;
use App\Livewire\Portal\Invoices\Index as PortalInvoices;
use App\Livewire\Portal\Invoices\Show as PortalInvoice;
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

    Route::get('/external-payments/{report}/evidence', ExternalPaymentEvidenceController::class)
        ->name('external-payments.evidence');

    Route::get('/commission-invoices/{invoice}/csv', CommissionInvoiceCsvController::class)
        ->name('commission-invoices.csv');

    Route::get('/commission-invoices/{invoice}/pdf', CommissionInvoicePdfController::class)
        ->name('commission-invoices.pdf');

    Route::get('/school-statements/{school}/{month}/csv', SchoolStatementCsvController::class)
        ->name('school-statements.csv');

    Route::get('/school-statements/{school}/{month}/pdf', SchoolStatementPdfController::class)
        ->name('school-statements.pdf');

    Route::get('/legal/serasa/{record}/evidence', [LegalDocumentController::class, 'serasaEvidence'])
        ->name('legal.serasa-evidence');

    Route::get('/legal/notices/{notice}/document', [LegalDocumentController::class, 'notice'])
        ->name('legal.notice-document');

    // Guided tour: marks a page's tour as seen (stops the auto-open on the next visit).
    Route::post('/tour/visto', TourSeenController::class)->middleware('throttle:60,1')->name('tour.seen');
});

// PSP notifications: no session/CSRF (excluded in bootstrap/app.php), signature checked by the adapter.
Route::post('/webhooks/payments/{provider}', PaymentWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.payments');

// Public payer page: opaque token, shows only that charge's payment instructions.
Route::get('/pagar/{token}', PayerPaymentController::class)
    ->middleware('throttle:30,1')
    ->name('payer.charge');

// Custom web app (Fortify auth): every operational screen. Filament (/admin) is only the admin back-office (CRUD).
Route::middleware(['auth', 'area:staff'])->prefix('app')->name('app.')->group(function (): void {
    Route::get('/', StaffHomeController::class)->name('dashboard');
    Route::get('/mesa', CollectorDesk::class)->name('desk');
    Route::get('/dividas', StaffDebts::class)->name('debts.index');
    Route::get('/dividas/{debt}', StaffDebt::class)->name('debts.show');
    Route::get('/juridico', LegalDesk::class)->name('legal.desk');
    Route::get('/juridico/casos', JudicialCases::class)->name('legal.cases.index');
    Route::get('/juridico/casos/{case}', JudicialCaseShow::class)->name('legal.cases.show');
    Route::get('/financeiro/atribuicoes', FinanceAttributions::class)->name('finance.attributions');
    Route::get('/financeiro/pagamentos-diretos', FinanceExternalPayments::class)->name('finance.external-payments');
    Route::get('/financeiro/comissoes', FinanceCommissions::class)->name('finance.commissions');
    Route::get('/financeiro/faturas', FinanceInvoices::class)->name('finance.invoices.index');
    Route::get('/financeiro/faturas/{invoice}', FinanceInvoice::class)->name('finance.invoices.show');
    Route::get('/relatorios', ManagerReports::class)->name('reports');
    Route::view('/conta', 'app.account')->name('account');
});

Route::middleware(['auth', 'area:portal'])->prefix('portal')->name('portal.')->group(function (): void {
    Route::get('/', PortalDashboard::class)->name('dashboard');
    Route::get('/dividas', PortalDebts::class)->name('debts.index');
    Route::get('/dividas/{debt}', PortalDebt::class)->name('debts.show');
    Route::get('/faturas', PortalInvoices::class)->name('invoices.index');
    Route::get('/faturas/{invoice}', PortalInvoice::class)->name('invoices.show');
    Route::get('/prestacao-de-contas', PortalStatement::class)->name('statement');
    Route::view('/conta', 'portal.account')->name('account');
});
