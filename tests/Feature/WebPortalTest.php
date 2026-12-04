<?php

namespace Tests\Feature;

use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\Debts\Index as DebtsIndex;
use App\Livewire\Portal\Debts\Show as DebtShow;
use App\Livewire\Portal\Statement;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\ContractVersioningService;
use App\Services\PaymentService;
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

    /** R$ 600 received by the office + R$ 300 received by the school, both confirmed. */
    private function payments(): void
    {
        $service = app(PaymentService::class);
        foreach ([[60000, Payment::RECEIVED_BY_OFFICE], [30000, Payment::RECEIVED_BY_SCHOOL]] as [$cents, $receivedBy]) {
            $service->confirm($service->record($this->debt, $cents, CarbonImmutable::today(), $receivedBy, $this->finance), $cents, $this->finance, 'Extrato.');
        }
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

        $payment = Payment::sole();
        $this->assertSame([30000, Payment::STATUS_REPORTED, 'pix', Payment::RECEIVED_BY_SCHOOL, (int) $this->viewer->id],
            [$payment->amount_cents, $payment->status, $payment->method, $payment->received_by, (int) $payment->reported_by]);
        Storage::disk('private')->assertExists($payment->evidence_path);
        $this->assertSame(0, (int) $this->debt->paymentAllocations()->sum('amount_cents'), 'a record is not money until finance confirms it');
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
        $this->actingAs($this->finance)->get('/portal/prestacao-de-contas')->assertRedirect('/app');
    }
}
