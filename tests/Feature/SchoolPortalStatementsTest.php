<?php

namespace Tests\Feature;

use App\Filament\School\Pages\MonthlyStatement;
use App\Filament\School\Resources\CommissionInvoices\Pages\ListCommissionInvoices;
use App\Filament\School\Resources\CommissionInvoices\Pages\ViewCommissionInvoice;
use App\Filament\School\Resources\CommissionInvoices\RelationManagers\LinesRelationManager;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionDispute;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolPaymentAccount;
use App\Models\Student;
use App\Models\User;
use App\Payments\Providers\FakePaymentProvider;
use App\Services\AttributionService;
use App\Services\ChargeService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\MonthlyClosingService;
use App\Services\PaymentReconciliationService;
use App\Services\SchoolStatementService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Fictional 10% rate used only to exercise the math. */
class SchoolPortalStatementsTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    private User $viewer;

    private User $finance;

    private Debt $debt;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.providers.fake.webhook_secret' => 'test-secret']);
        Filament::setCurrentPanel(Filament::getPanel('escola'));
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $this->schoolA = School::factory()->create(['name' => 'Escola A']);
        $this->schoolB = School::factory()->create(['name' => 'Escola B']);
        $this->viewer = $this->user('school_viewer', $this->schoolA);
        $this->finance = $this->user('finance');

        $contract = CommercialContract::create(['school_id' => $this->schoolA->id, 'reference_code' => 'CT-A', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['rate_type' => 'percentage', 'rate_bps' => 1000]);

        $this->debt = Debt::create([
            'school_id' => $this->schoolA->id,
            'student_id' => Student::create(['school_id' => $this->schoolA->id, 'name' => 'Aluno Gama', 'enrollment_code' => 'RA-1', 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $this->schoolA->id, 'name' => 'Resp', 'document' => '12345678901', 'document_type' => 'cpf'])->id,
            'external_reference' => 'ERP-77',
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
        $this->debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);
    }

    private function user(string $role, ?School $school = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => $role]));
        if ($school) {
            $user->schools()->attach($school);
        }

        return $user;
    }

    /** October: R$ 600 charged; R$ 600 paid via BomTrato; R$ 300 paid directly to the school. */
    private function octoberActivity(): void
    {
        $account = SchoolPaymentAccount::create(['school_id' => $this->schoolA->id, 'provider' => 'fake', 'provider_account_ref' => 'acc',
            'beneficiary_name' => 'Escola A', 'beneficiary_document' => '00000000000191', 'verification_status' => 'verified']);
        $charge = app(ChargeService::class)->issue($account, [['debt' => $this->debt, 'amount_cents' => 60000]], 'pix', CarbonImmutable::today()->addDay(), $this->user('manager'));

        $body = json_encode(['id' => 'evt_1', 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 60000]);
        $this->call('POST', route('webhooks.payments', 'fake'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakePaymentProvider::sign($body)], content: $body)->assertOk();

        $reconciliation = app(PaymentReconciliationService::class);
        $reconciliation->verifyExternalReport($reconciliation->reportExternalPayment($this->debt, 30000, CarbonImmutable::today(), $this->finance), 30000, $this->finance, 'Extrato.');
    }

    public function test_statement_keeps_charged_negotiated_and_received_apart(): void
    {
        $this->octoberActivity();

        $s = app(SchoolStatementService::class)->forMonth($this->schoolA->id, CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(60000, $s['charged_cents']);
        $this->assertSame(0, $s['negotiated_cents']);
        $this->assertSame(60000, $s['received_platform_cents']);
        $this->assertSame(30000, $s['received_direct_cents']);
        $this->assertSame(90000, $s['received_cents']);
        $this->assertCount(2, $s['receipts']);

        $other = app(SchoolStatementService::class)->forMonth($this->schoolB->id, CarbonImmutable::parse('2026-10-01'));
        $this->assertSame(0, $other['received_cents']);
    }

    public function test_portal_statement_page_and_csv_are_limited_to_the_users_schools(): void
    {
        $this->octoberActivity();
        $this->actingAs($this->viewer);

        Livewire::test(MonthlyStatement::class)
            ->assertSee('R$ 900,00')
            ->assertSee('Aluno Gama')
            ->set('schoolId', $this->schoolB->id) // tampered Livewire state
            ->assertDontSee('Aluno Gama');

        $csv = $this->get(route('school-statements.csv', ['school' => $this->schoolA->id, 'month' => '2026-10']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Total recebido";900,00', $csv);
        $this->assertStringContainsString('"Aluno Gama";ERP-77;"Direto à escola";Pagamento;300,00', $csv);

        $this->get(route('school-statements.csv', ['school' => $this->schoolB->id, 'month' => '2026-10']))->assertForbidden();

        // PDF: same data and rules as the CSV.
        $pdf = $this->get(route('school-statements.pdf', ['school' => $this->schoolA->id, 'month' => '2026-10']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->get(route('school-statements.pdf', ['school' => $this->schoolB->id, 'month' => '2026-10']))->assertForbidden();
        $this->actingAs($this->user('collector'))
            ->get(route('school-statements.csv', ['school' => $this->schoolA->id, 'month' => '2026-10']))->assertForbidden();
    }

    public function test_school_sees_its_invoices_and_can_contest_a_commission(): void
    {
        $this->octoberActivity();
        $action = app(DebtLifecycleService::class)->logAction($this->debt, [
            'channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'promise_to_pay', 'acted_at' => now()->subDays(5),
        ], $this->user('collector'));
        foreach (AttributionDecision::all() as $decision) {
            app(AttributionService::class)->decide($decision, true, $this->finance, 'Contato documentado.', [$action->id]);
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $invoiceA = app(MonthlyClosingService::class)->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $this->finance);
        $invoiceB = CommissionInvoice::create(['school_id' => $this->schoolB->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'total_cents' => 1]);
        $this->assertSame(9000, $invoiceA->total_cents);

        $this->actingAs($this->viewer);
        Livewire::test(ListCommissionInvoices::class)
            ->assertCanSeeTableRecords([$invoiceA])
            ->assertCanNotSeeTableRecords([$invoiceB]);

        $this->get(ViewCommissionInvoice::getUrl(['record' => $invoiceA], panel: 'escola'))->assertOk();
        $this->get(ViewCommissionInvoice::getUrl(['record' => $invoiceB], panel: 'escola'))->assertNotFound();
        $this->get(route('commission-invoices.csv', $invoiceA))->assertOk();
        $this->get(route('commission-invoices.csv', $invoiceB))->assertForbidden();
        $this->assertStringStartsWith('%PDF-', $this->get(route('commission-invoices.pdf', $invoiceA))->assertOk()->getContent());
        $this->get(route('commission-invoices.pdf', $invoiceB))->assertForbidden();

        $line = $invoiceA->lines()->first();
        Livewire::test(LinesRelationManager::class, ['ownerRecord' => $invoiceA, 'pageClass' => ViewCommissionInvoice::class])
            ->callAction(TestAction::make('dispute')->table($line), data: ['reason' => 'Responsável pagou por iniciativa própria.'])
            ->assertNotified('Contestação enviada');

        $this->assertSame(CommissionDispute::STATUS_OPEN, CommissionDispute::sole()->status);
        $this->assertSame((int) $this->viewer->id, (int) CommissionDispute::sole()->opened_by);
    }
}
