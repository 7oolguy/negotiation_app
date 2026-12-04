<?php

namespace Tests\Feature;

use App\Livewire\App\Statements;
use App\Livewire\Portal\Statement;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\Statement as ClosedStatement;
use App\Models\Student;
use App\Models\User;
use App\Services\ContractVersioningService;
use App\Services\PaymentService;
use App\Services\SchoolStatementService;
use Carbon\CarbonImmutable;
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
        $this->withoutVite();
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
            'stage' => Debt::STAGE_COLLECTION,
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

    /** October: R$ 600 paid through the collection, R$ 300 straight at the school, plus one still waiting to be checked. */
    private function octoberActivity(): void
    {
        $service = app(PaymentService::class);
        foreach ([[60000, Payment::VIA_COLLECTION], [30000, Payment::VIA_SCHOOL]] as [$cents, $paidVia]) {
            $service->confirm($service->record($this->debt, $cents, CarbonImmutable::today(), $paidVia, $this->finance), $cents, $this->finance, 'Extrato.');
        }
        $service->record($this->debt, 5000, CarbonImmutable::today(), Payment::VIA_SCHOOL, $this->viewer); // not money yet
    }

    private function statement(string $month = '2026-10-01'): array
    {
        return app(SchoolStatementService::class)->forMonth($this->schoolA->id, CarbonImmutable::parse($month));
    }

    /** A new contract version (the latest version in effect wins). */
    private function contract(array $rules): void
    {
        app(ContractVersioningService::class)->createVersion(CommercialContract::where('school_id', $this->schoolA->id)->sole(), ['rate_type' => 'percentage', ...$rules]);
    }

    public function test_fee_is_the_contract_rate_on_money_received_and_the_school_keeps_the_money(): void
    {
        $this->octoberActivity();
        $s = $this->statement();

        $this->assertSame([0, 90000, 9000, 0, 9000], [$s['negotiated_cents'], $s['received_cents'], $s['fee_cents'], $s['expenses_cents'], $s['total_due_cents']]);
        $this->assertTrue($s['fee_complete']);
        $this->assertSame([1000, 1000], $s['receipts']->pluck('rate_bps')->all());
        $this->assertSame(0, app(SchoolStatementService::class)->forMonth($this->schoolB->id, CarbonImmutable::parse('2026-10-01'))['received_cents']);
    }

    public function test_direct_payments_follow_the_contract_setting(): void
    {
        $this->contract(['rate_bps' => 1000, 'fee_on_direct_payments' => false]);
        $this->octoberActivity();

        $s = $this->statement();
        $this->assertSame(6000, $s['fee_cents']); // only the R$ 600 paid through the collection
        $this->assertSame('Pago direto na escola: sem honorários por contrato.', $s['receipts']->firstWhere('paid_via', Payment::VIA_SCHOOL)['fee_note']);
    }

    public function test_judicial_stage_uses_the_judicial_rate_and_blocks_closing_when_missing(): void
    {
        $this->debt->update(['stage' => Debt::STAGE_JUDICIAL]);
        $this->octoberActivity();
        $this->travelTo(CarbonImmutable::parse('2026-11-05'));

        $s = $this->statement();
        $this->assertFalse($s['fee_complete']);
        $this->assertSame('Contrato sem taxa de honorários para a etapa judicial.', $s['receipts']->first()['fee_note']);
        $this->assertRefused(fn () => app(SchoolStatementService::class)->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $this->finance), 'Complete o contrato');

        // Completing the contract (a new version) fixes the month without touching payments.
        $this->contract(['rate_bps' => 1000, 'judicial_rate_bps' => 2000]);
        $this->assertSame(18000, $this->statement()['fee_cents']);
    }

    public function test_refund_cancels_its_fee_in_the_month_it_happens(): void
    {
        $service = app(PaymentService::class);
        $payment = $service->confirm($service->record($this->debt, 33333, CarbonImmutable::today(), Payment::VIA_COLLECTION, $this->finance), 33333, $this->finance, 'Extrato.');
        $this->travelTo(CarbonImmutable::parse('2026-11-03'));
        $service->refund($payment, $this->finance, 'Pix devolvido.');

        $this->assertSame(3333, $this->statement('2026-10-01')['fee_cents']); // half-up rounding
        $november = $this->statement('2026-11-01');
        $this->assertSame([-33333, -3333], [$november['received_cents'], $november['fee_cents']]);
    }

    public function test_expenses_and_closing_freeze_the_month(): void
    {
        $this->octoberActivity();
        $statements = app(SchoolStatementService::class);
        $lawyer = $this->user('legal');

        $expense = $statements->addExpense($this->schoolA, ['description' => 'Custas iniciais', 'amount_cents' => 35000, 'incurred_on' => '2026-10-08', 'authorization' => 'Cláusula 5', 'debt_id' => $this->debt->id], $lawyer);
        $this->assertRefused(fn () => $statements->addExpense($this->schoolA, ['description' => 'x', 'amount_cents' => 1, 'incurred_on' => '2026-10-08', 'authorization' => 'x'], $this->user('collector')), 'financeiro ou o jurídico');
        $this->assertSame(9000 + 35000, $this->statement()['total_due_cents']);

        // Only past months close, only finance closes, and closing twice returns the same statement.
        $this->assertRefused(fn () => $statements->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $this->finance), 'meses já encerrados');
        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $this->assertRefused(fn () => $statements->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $lawyer), 'Somente o financeiro');
        $closed = $statements->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $this->finance);
        $this->assertTrue($closed->is($statements->close($this->schoolA, CarbonImmutable::parse('2026-10-01'), $this->finance)));
        $this->assertSame([44000, $closed->id], [$closed->total_due_cents, $expense->refresh()->statement_id]);

        // Frozen: later contract changes and expenses do not touch it.
        $this->contract(['rate_bps' => 5000]);
        $this->assertSame(9000, $this->statement()['fee_cents']);
        $this->assertRefused(fn () => $statements->addExpense($this->schoolA, ['description' => 'Tarde', 'amount_cents' => 100, 'incurred_on' => '2026-10-20', 'authorization' => 'x'], $this->finance), 'já foi fechada');
        $this->assertRefused(fn () => $statements->removeExpense($expense, $this->finance), 'já foi fechada');
    }

    public function test_portal_statement_page_and_csv_are_limited_to_the_users_schools(): void
    {
        $this->octoberActivity();
        $this->actingAs($this->viewer);

        Livewire::test(Statement::class)
            ->assertSee('R$ 900,00')->assertSee('R$ 90,00')
            ->assertSee('Aluno Gama')
            ->set('schoolId', $this->schoolB->id) // tampered Livewire state
            ->assertDontSee('Aluno Gama');

        $csv = $this->get(route('school-statements.csv', ['school' => $this->schoolA->id, 'month' => '2026-10']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Recebido pela escola";900,00', $csv);
        $this->assertStringContainsString('"Total devido ao escritório";90,00', $csv);
        $this->assertStringContainsString('"Aluno Gama";ERP-77;"Direto na escola";Pagamento;300,00;10,00;30,00;', $csv);

        $this->get(route('school-statements.csv', ['school' => $this->schoolB->id, 'month' => '2026-10']))->assertForbidden();

        // PDF: same data and rules as the CSV.
        $pdf = $this->get(route('school-statements.pdf', ['school' => $this->schoolA->id, 'month' => '2026-10']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->get(route('school-statements.pdf', ['school' => $this->schoolB->id, 'month' => '2026-10']))->assertForbidden();
        $this->actingAs($this->user('collector'))
            ->get(route('school-statements.csv', ['school' => $this->schoolA->id, 'month' => '2026-10']))->assertForbidden();
    }

    public function test_staff_statement_page_records_expenses_and_closes(): void
    {
        $this->octoberActivity();
        $this->travelTo(CarbonImmutable::parse('2026-11-05'));

        foreach (['collector', 'school_viewer'] as $role) {
            $this->actingAs($this->user($role, $role === 'school_viewer' ? $this->schoolA : null));
            $this->get('/app/prestacao-de-contas')->assertStatus($role === 'collector' ? 403 : 302);
        }

        $this->actingAs($this->finance);
        Livewire::test(Statements::class, ['schoolId' => (string) $this->schoolA->id])
            ->set('schoolId', (string) $this->schoolA->id)->set('month', '2026-10-01')
            ->assertSee('R$ 90,00')
            ->call('show', 'expense')
            ->set('description', 'Correio AR')->set('amount', '25,00')->set('incurredOn', '2026-10-09')->set('authorization', 'E-mail da escola')
            ->set('caseReference', 'NAO-EXISTE')->call('addExpense')->assertHasErrors('caseReference')
            ->set('caseReference', 'ERP-77')->call('addExpense')->assertSee('Despesa registrada.')->assertSee('R$ 115,00')
            ->call('close')->assertSee('Mês fechado.');

        $this->assertSame(11500, ClosedStatement::sole()->total_due_cents);
    }

    private function assertRefused(callable $call, string $message): void
    {
        try {
            $call();
        } catch (\DomainException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("Expected refusal: {$message}");
    }
}
