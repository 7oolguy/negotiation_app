<?php

namespace Tests\Feature;

use App\Livewire\App\Reports\ManagerReports;
use App\Models\CollectionAction;
use App\Models\Debt;
use App\Models\DebtAssignment;
use App\Models\Guardian;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 6 of the web app: manager reports under /app/relatorios. */
class WebReportsTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00'));

        $this->schoolA = School::factory()->create(['name' => 'Escola Alfa']);
        $this->schoolB = School::factory()->create(['name' => 'Escola Beta']);
        $this->manager = $this->user('manager', 'Gerente');

        // Fixture: Alfa has a worked, partly recovered debt; Beta only an untouched one.
        $collector = $this->user('collector', 'Cobradora Ana');
        $debt = $this->debt($this->schoolA, 100000);
        $this->debt($this->schoolB, 50000);
        DebtAssignment::create(['debt_id' => $debt->id, 'collector_id' => $collector->id, 'assigned_at' => '2026-10-01 00:00']);
        foreach (['promise_to_pay', 'no_answer'] as $outcome) {
            CollectionAction::create(['debt_id' => $debt->id, 'user_id' => $collector->id, 'channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => $outcome, 'acted_at' => '2026-10-05 09:00']);
        }
        $tx = PaymentTransaction::create([
            'source' => 'platform', 'type' => 'payment', 'provider' => 'fake', 'provider_transaction_id' => uniqid('tx-'),
            'amount_cents' => 25000, 'status' => 'confirmed', 'paid_at' => now(),
        ]);
        PaymentAllocation::create(['payment_transaction_id' => $tx->id, 'debt_id' => $debt->id, 'amount_cents' => 25000]);
    }

    private function user(string $role, string $name, ?School $school = null): User
    {
        $user = tap(User::factory()->create(['name' => $name]))->assignRole($role);
        $school && $user->schools()->attach($school);

        return $user;
    }

    private function debt(School $school, int $principal): Debt
    {
        return Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => 'Aluno', 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => $principal,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
    }

    public function test_only_managers_reach_the_reports(): void
    {
        foreach (['collector', 'finance', 'legal'] as $role) {
            $this->actingAs($this->user($role, ucfirst($role)));
            $this->get('/app/relatorios')->assertForbidden();
            Livewire::test(ManagerReports::class)->assertForbidden();
            $this->get('/app')->assertDontSee('Relatórios gerenciais');
        }

        // School users never enter the staff area (sent to their portal).
        $this->actingAs($this->user('school_viewer', 'Esc', $this->schoolA));
        $this->get('/app/relatorios')->assertRedirect('/portal');

        $this->actingAs($this->manager);
        $this->get('/app/relatorios')->assertOk()->assertSee('Ações de cobrança por canal');
        // Sidebar item plus the home card now opening the web app instead of Filament.
        $this->get('/app')->assertSee('Gestão')->assertSee(route('app.reports'))->assertDontSee('/admin/manager-reports');
    }

    public function test_figures_are_rendered_for_the_default_period(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(ManagerReports::class)
            ->assertSet('from', '2026-10-01')->assertSet('to', '2026-10-20')
            // Channel: 2 phone actions, 1 contact (promise) = 50%.
            ->assertSeeInOrder(['Telefone', '2', '1', '1', '50,0%', '1'])
            // Alfa: R$ 1.000 portfolio, R$ 250 recovered = 25%; Beta untouched.
            ->assertSeeInOrder(['Escola Alfa', 'R$ 1.000,00', 'R$ 250,00', 'R$ 250,00', '25,0%'])
            ->assertSeeInOrder(['Escola Beta', 'R$ 500,00', 'R$ 0,00', 'R$ 0,00', '0,0%'])
            ->assertSeeInOrder(['Cobradora Ana', '1', '2', '1', '1', 'R$ 250,00'])
            // Aging: both debts have no installments; open = 750 + 500.
            ->assertSeeInOrder(['Sem parcelas (sem vencimento)', '2 dívida(s)', 'R$ 1.250,00', '100,0%']);
    }

    public function test_invalid_period_shows_the_message_instead_of_failing(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(ManagerReports::class)
            ->set('from', '2026-10-31')->set('to', '2026-10-01')
            ->assertSee('Período inválido')->assertDontSee('Ações de cobrança por canal')
            ->set('from', 'lixo')->set('to', '2026-10-01')
            ->assertSee('Período inválido');

        $this->get('/app/relatorios?de=2026-13-45')->assertOk()->assertSee('Período inválido');
    }

    public function test_school_filter_scopes_every_section(): void
    {
        $this->actingAs($this->manager);

        Livewire::test(ManagerReports::class)
            ->set('schoolId', (string) $this->schoolB->id)
            ->assertSee('Escola Beta')->assertDontSee('Cobradora Ana')->assertDontSee('R$ 1.000,00')
            ->assertSee('Nenhuma ação registrada no período.')
            ->assertSeeInOrder(['Total', 'R$ 500,00']);

        // From the URL too.
        $this->get('/app/relatorios?escola='.$this->schoolA->id)->assertOk()
            ->assertSee('Cobradora Ana')->assertSeeInOrder(['Total', 'R$ 750,00']);
    }

    public function test_forged_school_id_in_the_url_falls_back_to_every_school(): void
    {
        $this->actingAs($this->manager);

        foreach (['999999', '1 OR 1=1', '-1'] as $forged) {
            $this->get('/app/relatorios?'.http_build_query(['escola' => $forged]))->assertOk()
                ->assertSee('Cobradora Ana')->assertSeeInOrder(['Total', 'R$ 1.250,00']);
        }
    }
}
