<?php

namespace Tests\Feature;

use App\Filament\Pages\ManagerReports;
use App\Models\CollectionAction;
use App\Models\Debt;
use App\Models\DebtAssignment;
use App\Models\Guardian;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\ManagerReportService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase10ManagerReportsTest extends TestCase
{
    use RefreshDatabase;

    private School $schoolA;

    private School $schoolB;

    private User $collector;

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00'));

        $this->schoolA = School::factory()->create(['name' => 'Escola A']);
        $this->schoolB = School::factory()->create(['name' => 'Escola B']);
        $this->collector = $this->user('collector', 'Cobradora Ana');
        $this->from = CarbonImmutable::parse('2026-10-01');
        $this->to = CarbonImmutable::parse('2026-10-31');
    }

    private function user(string $role, string $name = 'Usuário'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(Role::firstOrCreate(['name' => $role]));

        return $user;
    }

    private function debt(School $school, int $principal, string $status = Debt::STATUS_ACTIVE_COLLECTION): Debt
    {
        return Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => 'Aluno', 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => $principal,
            'status' => $status,
        ]);
    }

    private function pay(Debt $debt, int $cents): PaymentAllocation
    {
        $tx = PaymentTransaction::create([
            'source' => 'platform', 'type' => 'payment', 'provider' => 'fake', 'provider_transaction_id' => uniqid('tx-'),
            'amount_cents' => $cents, 'status' => 'confirmed', 'paid_at' => now(),
        ]);

        return PaymentAllocation::create(['payment_transaction_id' => $tx->id, 'debt_id' => $debt->id, 'amount_cents' => $cents]);
    }

    private function act(Debt $debt, string $channel, string $outcome, string $at, ?User $user = null): void
    {
        CollectionAction::create([
            'debt_id' => $debt->id, 'user_id' => ($user ?? $this->collector)->id,
            'channel' => $channel, 'outcome' => $outcome, 'acted_at' => $at,
        ]);
    }

    public function test_actions_by_channel_count_contacts_and_promises_in_period_only(): void
    {
        $debt = $this->debt($this->schoolA, 100000);
        $this->act($debt, CollectionAction::CHANNEL_PHONE, 'no_answer', '2026-10-02 09:00');
        $this->act($debt, CollectionAction::CHANNEL_PHONE, 'promise_to_pay', '2026-10-03 09:00');
        $this->act($debt, CollectionAction::CHANNEL_WHATSAPP, 'contacted', '2026-10-31 23:59');
        $this->act($debt, CollectionAction::CHANNEL_WHATSAPP, 'contacted', '2026-09-30 23:59'); // before period
        $this->act($debt, CollectionAction::CHANNEL_EMAIL, 'message_sent', '2026-11-01 00:00'); // after period

        $rows = collect(app(ManagerReportService::class)->byChannel($this->from, $this->to))->keyBy('channel');

        $this->assertSame(['phone', 'whatsapp'], $rows->keys()->sort()->values()->all());
        $this->assertSame(['actions' => 2, 'debts' => 1, 'contacted' => 1, 'promises' => 1], collect($rows['phone'])->only('actions', 'debts', 'contacted', 'promises')->all());
        $this->assertSame(1, $rows['whatsapp']['contacted']);
    }

    public function test_recovery_by_school_is_net_of_refunds_and_scoped_by_school(): void
    {
        $a = $this->debt($this->schoolA, 100000);
        $b = $this->debt($this->schoolB, 50000);

        $this->travelTo(CarbonImmutable::parse('2026-09-15 10:00'));
        $this->pay($a, 10000); // before period: counts in total, not in period

        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));
        $paid = $this->pay($a, 30000);
        PaymentAllocation::create([ // refund of R$ 50 in the period
            'payment_transaction_id' => $paid->payment_transaction_id, 'debt_id' => $a->id,
            'reverses_allocation_id' => $paid->id, 'amount_cents' => -5000,
        ]);
        $this->pay($b, 50000);

        $service = app(ManagerReportService::class);
        $rows = collect($service->recoveryBySchool($this->from, $this->to))->keyBy('school');

        $this->assertSame(100000, $rows['Escola A']['portfolio_cents']);
        $this->assertSame(25000, $rows['Escola A']['recovered_period_cents']);
        $this->assertSame(35000, $rows['Escola A']['recovered_total_cents']);
        $this->assertSame(3500, $rows['Escola A']['rate_bps']); // 35%
        $this->assertSame(10000, $rows['Escola B']['rate_bps']); // 100%

        $onlyB = $service->recoveryBySchool($this->from, $this->to, $this->schoolB->id);
        $this->assertCount(1, $onlyB);
        $this->assertSame('Escola B', $onlyB[0]['school']);
    }

    public function test_collector_gets_credit_only_while_assignment_was_active(): void
    {
        $other = $this->user('collector', 'Cobrador Beto');
        $debt = $this->debt($this->schoolA, 100000);
        $closedDebt = $this->debt($this->schoolA, 10000, Debt::STATUS_SETTLED);

        DebtAssignment::create(['debt_id' => $debt->id, 'collector_id' => $this->collector->id, 'assigned_at' => '2026-10-01 00:00', 'ended_at' => '2026-10-11 00:00']);
        DebtAssignment::create(['debt_id' => $debt->id, 'collector_id' => $other->id, 'assigned_at' => '2026-10-11 00:00']);
        DebtAssignment::create(['debt_id' => $closedDebt->id, 'collector_id' => $other->id, 'assigned_at' => '2026-10-01 00:00']);

        $this->act($debt, CollectionAction::CHANNEL_PHONE, 'promise_to_pay', '2026-10-05 09:00');
        $this->act($debt, CollectionAction::CHANNEL_SYSTEM, 'note', '2026-10-05 09:00'); // generated, not counted

        $this->travelTo(CarbonImmutable::parse('2026-10-05 10:00'));
        $this->pay($debt, 20000); // Ana's assignment
        $this->travelTo(CarbonImmutable::parse('2026-10-15 10:00'));
        $this->pay($debt, 7000); // Beto's assignment

        $rows = collect(app(ManagerReportService::class)->byCollector($this->from, $this->to))->keyBy('name');

        $this->assertSame(['active_cases' => 0, 'actions' => 1, 'debts_touched' => 1, 'promises' => 1, 'recovered_period_cents' => 20000],
            collect($rows['Cobradora Ana'])->except('user_id', 'name')->all());
        // Settled debts are not active cases.
        $this->assertSame(1, $rows['Cobrador Beto']['active_cases']);
        $this->assertSame(7000, $rows['Cobrador Beto']['recovered_period_cents']);
    }

    public function test_aging_buckets_open_installments_by_days_overdue(): void
    {
        $debt = $this->debt($this->schoolA, 0);
        $today = CarbonImmutable::today(); // 2026-10-20
        $debt->installments()->create(['installment_number' => 1, 'due_date' => $today->addDays(5), 'principal_cents' => 1000]);
        $debt->installments()->create(['installment_number' => 2, 'due_date' => $today, 'principal_cents' => 2000]);
        $debt->installments()->create(['installment_number' => 3, 'due_date' => $today->subDays(45), 'principal_cents' => 3000, 'paid_cents' => 500, 'status' => 'partial']);
        $debt->installments()->create(['installment_number' => 4, 'due_date' => $today->subDays(400), 'principal_cents' => 4000]);
        $debt->installments()->create(['installment_number' => 5, 'due_date' => $today->subDays(400), 'principal_cents' => 9999, 'paid_cents' => 9999, 'status' => 'paid']);

        $settled = $this->debt($this->schoolA, 0, Debt::STATUS_SETTLED);
        $settled->installments()->create(['installment_number' => 1, 'due_date' => $today->subDays(10), 'principal_cents' => 8888]);

        $noInstallments = $this->debt($this->schoolA, 6000);
        $this->pay($noInstallments, 1000);

        $aging = app(ManagerReportService::class)->aging($today);
        $buckets = collect($aging['buckets'])->keyBy('key');

        $this->assertSame(1000, $buckets['not_due']['open_cents']);
        $this->assertSame(2000, $buckets['0_30']['open_cents']);
        $this->assertSame(2500, $buckets['31_60']['open_cents']);
        $this->assertSame(1, $buckets['over_365']['installments']);
        $this->assertSame(4000, $buckets['over_365']['open_cents']);
        $this->assertSame(['debts' => 1, 'open_cents' => 5000], $aging['no_due_date']);
        $this->assertSame(1000 + 2000 + 2500 + 4000 + 5000, $aging['total_cents']);
    }

    public function test_only_managers_can_open_the_reports_page(): void
    {
        $this->debt($this->schoolA, 100000);

        $this->actingAs($this->user('manager'));
        Livewire::test(ManagerReports::class)
            ->assertOk()
            ->assertSee('Ações de cobrança por canal')
            ->assertSee('Escola A')
            ->set('from', '2026-10-31')->set('to', '2026-10-01')
            ->assertSee('Período inválido');

        foreach (['collector', 'finance', 'legal', 'school_viewer'] as $role) {
            $this->actingAs($this->user($role));
            $this->assertFalse(ManagerReports::canAccess(), "{$role} must not see manager reports");
        }
    }
}
