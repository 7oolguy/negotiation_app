<?php

namespace Tests\Feature;

use App\Livewire\Portal\Dashboard;
use App\Livewire\Portal\Debts\Index as PortalDebts;
use App\Models\Agreement;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AgreementService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\PaymentReconciliationService;
use App\Services\SchoolPortalMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** School portal (/portal, web app): read-only, own schools only, no internal data. */
class SchoolPortalTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->schoolA = School::factory()->create(['name' => 'Escola A']);
        $this->schoolB = School::factory()->create(['name' => 'Escola B']);
        $this->viewer = $this->user('school_viewer', $this->schoolA);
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

    private function debt(School $school, string $student = 'Aluno'): Debt
    {
        $debt = Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => $student, 'enrollment_code' => fake()->unique()->numerify('RA-####'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => fake()->unique()->numerify('###########'), 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
        $debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        return $debt;
    }

    public function test_only_school_users_with_a_school_enter_the_portal(): void
    {
        $this->actingAs($this->viewer)->get('/portal')->assertOk();
        $this->actingAs($this->user('manager'))->get('/portal')->assertRedirect('/app');
        $this->actingAs($this->user('school_viewer'))->get('/portal')->assertForbidden();
    }

    public function test_school_sees_only_its_debts_and_never_internal_notes(): void
    {
        $debtA = $this->debt($this->schoolA, 'Aluno da Escola A');
        $debtB = $this->debt($this->schoolB, 'Aluno da Escola B');

        $operator = $this->user('collector');
        $service = app(DebtLifecycleService::class);
        $service->logAction($debtA, ['channel' => CollectionAction::CHANNEL_WHATSAPP, 'outcome' => 'contacted', 'notes' => 'Mensagem pública enviada'], $operator);
        $service->logAction($debtA, ['channel' => CollectionAction::CHANNEL_INTERNAL_NOTE, 'outcome' => 'note', 'notes' => 'Avaliação jurídica confidencial'], $operator);

        $this->actingAs($this->viewer);

        Livewire::test(PortalDebts::class)
            ->assertSee('Aluno da Escola A')
            ->assertDontSee('Aluno da Escola B');

        $this->get(route('portal.debts.show', $debtA))
            ->assertOk()
            ->assertSee('Mensagem pública enviada')
            ->assertDontSee('Avaliação jurídica confidencial');

        $this->get(route('portal.debts.show', $debtB))->assertNotFound();
        $this->get("/portal/dividas/{$debtA->id}/editar")->assertNotFound(); // read-only: no edit page exists
    }

    public function test_agreement_internal_notes_stay_hidden(): void
    {
        $contract = CommercialContract::create(['school_id' => $this->schoolA->id, 'reference_code' => 'CT-A', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['approval_rules' => ['max_installments' => '6']]);
        $debt = $this->debt($this->schoolA);
        app(AgreementService::class)->propose($debt, ['kind' => Agreement::KIND_AGREEMENT, 'entry_amount_cents' => 40000,
            'installments_count' => 2, 'first_due_date' => now()->addWeek()->toDateString(), 'notes' => 'Responsável tem margem para pagar mais'], $this->user('collector'));

        $this->actingAs($this->viewer)
            ->get(route('portal.debts.show', $debt))
            ->assertOk()
            ->assertSee('Acordo Formal')
            ->assertDontSee('margem para pagar mais');
    }

    public function test_dashboard_separates_open_agreed_and_received_values(): void
    {
        $finance = $this->user('finance');
        $paid = $this->debt($this->schoolA);
        $this->debt($this->schoolA); // untouched: 100000 open
        $this->debt($this->schoolB); // other school: never counted

        $reconciliation = app(PaymentReconciliationService::class);
        $reconciliation->verifyExternalReport(
            $reconciliation->reportExternalPayment($paid, 30000, CarbonImmutable::yesterday(), $finance), 30000, $finance, 'Conferido.',
        );

        $m = app(SchoolPortalMetrics::class)->for($this->viewer);

        $this->assertSame(170000, $m['open_cents']);
        $this->assertSame(30000, $m['recovered_cents']);
        $this->assertSame(2, $m['debts_in_collection']);

        $this->actingAs($this->viewer);
        Livewire::test(Dashboard::class)->assertSee('R$ 1.700,00')->assertSee('R$ 300,00');
    }

    // Reporting a payment (pending until finance verifies): WebPortalTest::test_school_reports_a_payment_for_finance_to_verify.
}
