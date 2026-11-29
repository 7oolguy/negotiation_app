<?php

namespace Tests\Feature;

use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\Debts\Index as DebtsIndex;
use App\Livewire\Portal\Debts\Show as DebtShow;
use App\Livewire\Portal\Invoices\Index as InvoicesIndex;
use App\Livewire\Portal\Invoices\Show as InvoiceShow;
use App\Livewire\Portal\Statement;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionDispute;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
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
use App\Support\MoneyInput;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Phase 2 of the web app: the school portal outside Filament. Fictional 10% rate. */
class WebPortalTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    private User $viewer;

    private User $finance;

    private Debt $debt;

    private Debt $otherDebt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['payments.providers.fake.webhook_secret' => 'test-secret']);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $this->schoolA = School::factory()->create(['name' => 'Escola A']);
        $this->schoolB = School::factory()->create(['name' => 'Escola B']);
        $this->viewer = $this->user('school_viewer', $this->schoolA);
        $this->finance = $this->user('finance');

        $contract = CommercialContract::create(['school_id' => $this->schoolA->id, 'reference_code' => 'CT-A', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['rate_type' => 'percentage', 'rate_bps' => 1000]);

        $this->debt = $this->debt($this->schoolA, 'Aluno Gama', 'ERP-77');
        $this->otherDebt = $this->debt($this->schoolB, 'Aluno Delta', 'ERP-99');
    }

    private function user(string $role, ?School $school = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => $role]));
        $school && $user->schools()->attach($school);

        return $user;
    }

    private function debt(School $school, string $student, string $reference): Debt
    {
        $debt = Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => $student, 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => "Resp {$student}", 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'external_reference' => $reference,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
        $debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        return $debt;
    }

    /** R$ 600 via BomTrato + R$ 300 paid directly to the school, both confirmed. */
    private function payments(): void
    {
        $account = SchoolPaymentAccount::create(['school_id' => $this->schoolA->id, 'provider' => 'fake', 'provider_account_ref' => 'acc',
            'beneficiary_name' => 'Escola A', 'beneficiary_document' => '00000000000191', 'verification_status' => 'verified']);
        $charge = app(ChargeService::class)->issue($account, [['debt' => $this->debt, 'amount_cents' => 60000]], 'pix', CarbonImmutable::today()->addDay(), $this->user('manager'));
        $body = json_encode(['id' => 'evt_1', 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 60000]);
        $this->call('POST', route('webhooks.payments', 'fake'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakePaymentProvider::sign($body)], content: $body)->assertOk();

        $reconciliation = app(PaymentReconciliationService::class);
        $reconciliation->verifyExternalReport($reconciliation->reportExternalPayment($this->debt, 30000, CarbonImmutable::today(), $this->finance), 30000, $this->finance, 'Extrato.');
    }

    public function test_money_input_parses_brazilian_amounts_without_floats(): void
    {
        $this->assertSame(125050, MoneyInput::toCents('1.250,50'));
        $this->assertSame(125050, MoneyInput::toCents('R$ 1250,5'));
        $this->assertSame(125050, MoneyInput::toCents('1250.50'));
        $this->assertSame(1, MoneyInput::toCents('0,01'));
        $this->assertNull(MoneyInput::toCents('12,345'));
        $this->assertNull(MoneyInput::toCents('abc'));
        $this->assertNull(MoneyInput::toCents('-10'));
    }

    public function test_dashboard_shows_only_the_users_schools_figures(): void
    {
        $this->payments();
        $this->actingAs($this->viewer);

        $this->get('/portal')->assertOk()->assertSee('Recebido (confirmado)');
        Livewire::test(Dashboard::class)->assertSee('R$ 900,00')->assertSee('R$ 100,00'); // received; R$ 1.000 - 900 open
    }

    public function test_debts_list_is_scoped_searchable_and_filterable(): void
    {
        $this->actingAs($this->viewer);
        $this->get('/portal/dividas')->assertOk()->assertSee('Aluno Gama')->assertDontSee('Aluno Delta');

        $second = $this->debt($this->schoolA, 'Aluno Sigma', 'ERP-88');
        $second->update(['status' => Debt::STATUS_SETTLED]);

        Livewire::test(DebtsIndex::class)
            ->set('search', 'Sigma')->assertSee('Aluno Sigma')->assertDontSee('Aluno Gama')
            ->set('search', '')->set('status', Debt::STATUS_SETTLED)->assertSee('Aluno Sigma')->assertDontSee('Aluno Gama')
            ->set('status', 'bogus')->assertSee('Aluno Gama'); // unknown status from the URL is ignored
    }

    public function test_debt_page_hides_other_schools_and_internal_notes(): void
    {
        CollectionAction::create(['debt_id' => $this->debt->id, 'channel' => 'phone', 'outcome' => 'contacted', 'notes' => 'Ligação feita']);
        CollectionAction::create(['debt_id' => $this->debt->id, 'channel' => 'internal_note', 'outcome' => 'note', 'notes' => 'Segredo interno']);
        $this->actingAs($this->viewer);

        $this->get("/portal/dividas/{$this->debt->id}")->assertOk()->assertSee('Ligação feita')->assertDontSee('Segredo interno');
        $this->get("/portal/dividas/{$this->otherDebt->id}")->assertNotFound();
    }

    public function test_school_reports_a_payment_for_finance_to_verify(): void
    {
        Storage::fake('private');
        $this->actingAs($this->viewer);

        Livewire::test(DebtShow::class, ['debt' => $this->debt])
            ->set('amount', '12,345')->call('report')->assertHasErrors('amount')
            ->set('amount', '300,00')->set('paidOn', '2026-10-11')->call('report')->assertHasErrors('paidOn') // future
            ->set('paidOn', '2026-10-09')->set('method', 'pix')
            ->set('evidence', UploadedFile::fake()->create('comprovante.pdf', 50, 'application/pdf'))
            ->call('report')->assertHasNoErrors()->assertSee('Pagamento informado');

        $report = ExternalPaymentReport::sole();
        $this->assertSame([30000, 'pending', 'pix', (int) $this->viewer->id], [$report->reported_amount_cents, $report->status, $report->payment_method, (int) $report->reported_by]);
        Storage::disk('private')->assertExists($report->evidence_path);
        $this->assertSame(0, (int) $this->debt->paymentAllocations()->sum('amount_cents'), 'a report is not money until finance verifies it');
    }

    public function test_invoices_are_scoped_and_commission_can_be_contested_once(): void
    {
        $this->payments();
        $action = app(DebtLifecycleService::class)->logAction($this->debt, ['channel' => 'phone', 'outcome' => 'promise_to_pay', 'acted_at' => now()->subDays(5)], $this->user('collector'));
        foreach (AttributionDecision::all() as $decision) {
            app(AttributionService::class)->decide($decision, true, $this->finance, 'Contato documentado.', [$action->id]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $invoiceA = app(MonthlyClosingService::class)->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $this->finance);
        $invoiceB = CommissionInvoice::create(['school_id' => $this->schoolB->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'total_cents' => 1]);

        $this->actingAs($this->viewer);
        Livewire::test(InvoicesIndex::class)->assertSee('R$ 90,00')->assertDontSee('R$ 0,01');
        $this->get("/portal/faturas/{$invoiceA->id}")->assertOk()->assertSee('Aluno Gama');
        $this->get("/portal/faturas/{$invoiceB->id}")->assertNotFound();

        $entry = $invoiceA->lines()->first()->entry;
        Livewire::test(InvoiceShow::class, ['invoice' => $invoiceA])
            ->set('contesting', $entry->id)->set('reason', '')->call('contest')->assertHasErrors('reason')
            ->set('reason', 'Responsável pagou por iniciativa própria.')->call('contest')->assertHasNoErrors()
            ->assertSee('Em análise')->assertDontSee('Enviar contestação');

        $this->assertSame([CommissionDispute::STATUS_OPEN, (int) $this->viewer->id], [CommissionDispute::sole()->status, (int) CommissionDispute::sole()->opened_by]);

        // A second dispute on the same entry is refused by the service.
        Livewire::test(InvoiceShow::class, ['invoice' => $invoiceA])
            ->set('contesting', $entry->id)->set('reason', 'De novo, por favor.')->call('contest')->assertHasErrors('reason');
        $this->assertSame(1, CommissionDispute::count());
    }

    public function test_forged_entry_id_from_another_invoice_is_rejected(): void
    {
        $invoice = CommissionInvoice::create(['school_id' => $this->schoolA->id, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'total_cents' => 0]);
        $this->actingAs($this->viewer);

        Livewire::test(InvoiceShow::class, ['invoice' => $invoice])
            ->set('contesting', 999)->set('reason', 'Tentativa forjada.')->call('contest')->assertNotFound();
        $this->assertSame(0, CommissionDispute::count());
    }

    public function test_statement_shows_receipts_and_ignores_forged_school_in_url(): void
    {
        $this->payments();
        $this->actingAs($this->viewer);

        $this->get('/portal/prestacao-de-contas')->assertOk()->assertSee('R$ 900,00')->assertSee('Aluno Gama');
        $this->get("/portal/prestacao-de-contas?escola={$this->schoolB->id}")->assertOk()->assertSee('Selecione uma escola')->assertDontSee('Aluno Gama');

        Livewire::test(Statement::class)->set('month', '2025-01-01')->assertSee('Selecione uma escola');
    }

    public function test_staff_is_kept_out_of_the_portal(): void
    {
        $this->actingAs($this->finance)->get('/portal/dividas')->assertRedirect('/app');
        $this->actingAs($this->finance)->get('/portal/faturas/1')->assertRedirect('/app');
    }
}
