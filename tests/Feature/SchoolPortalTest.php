<?php

namespace Tests\Feature;

use App\Filament\School\Resources\Debts\Pages\ListDebts;
use App\Filament\School\Resources\Debts\Pages\ViewDebt;
use App\Filament\School\Widgets\SchoolOverviewWidget;
use App\Models\Agreement;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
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
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SchoolPortalTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('escola'));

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
        $this->actingAs($this->viewer)->get('/escola')->assertOk();
        $this->actingAs($this->user('manager'))->get('/escola')->assertForbidden();
        $this->actingAs($this->user('school_viewer'))->get('/escola')->assertForbidden();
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

        Livewire::test(ListDebts::class)
            ->assertCanSeeTableRecords([$debtA])
            ->assertCanNotSeeTableRecords([$debtB]);

        $this->get(ViewDebt::getUrl(['record' => $debtA], panel: 'escola'))
            ->assertOk()
            ->assertSee('Mensagem pública enviada')
            ->assertDontSee('Avaliação jurídica confidencial');

        $this->get(ViewDebt::getUrl(['record' => $debtB], panel: 'escola'))->assertNotFound();
        $this->get('/escola/debts/'.$debtA->id.'/edit')->assertNotFound(); // no edit page exists
    }

    public function test_agreement_internal_notes_stay_hidden(): void
    {
        $contract = CommercialContract::create(['school_id' => $this->schoolA->id, 'reference_code' => 'CT-A', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['approval_rules' => ['max_installments' => '6']]);
        $debt = $this->debt($this->schoolA);
        app(AgreementService::class)->propose($debt, ['kind' => Agreement::KIND_AGREEMENT, 'entry_amount_cents' => 40000,
            'installments_count' => 2, 'first_due_date' => now()->addWeek()->toDateString(), 'notes' => 'Responsável tem margem para pagar mais'], $this->user('collector'));

        $this->actingAs($this->viewer)
            ->get(ViewDebt::getUrl(['record' => $debt], panel: 'escola'))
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
        Livewire::test(SchoolOverviewWidget::class)->assertSee('R$ 1.700,00')->assertSee('R$ 300,00');
    }

    public function test_school_can_report_a_payment_but_not_confirm_it(): void
    {
        $debt = $this->debt($this->schoolA);
        $this->actingAs($this->viewer);

        Livewire::test(ViewDebt::class, ['record' => $debt->getRouteKey()])
            ->callAction('reportExternalPayment', data: ['amount_cents' => 50000, 'paid_on' => today()->subDay()->toDateString()])
            ->assertNotified('Pagamento informado');

        $this->assertSame(ExternalPaymentReport::STATUS_PENDING, ExternalPaymentReport::sole()->status);
        $this->assertSame(0, (int) $debt->paymentAllocations()->sum('amount_cents'));
    }
}
