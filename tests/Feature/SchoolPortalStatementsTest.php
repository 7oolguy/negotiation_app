<?php

namespace Tests\Feature;

use App\Livewire\Portal\Statement;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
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

    /** October: R$ 600 received by the office, R$ 300 by the school, plus one still waiting to be checked. */
    private function octoberActivity(): void
    {
        $service = app(PaymentService::class);
        foreach ([[60000, Payment::RECEIVED_BY_OFFICE], [30000, Payment::RECEIVED_BY_SCHOOL]] as [$cents, $receivedBy]) {
            $service->confirm($service->record($this->debt, $cents, CarbonImmutable::today(), $receivedBy, $this->finance), $cents, $this->finance, 'Extrato.');
        }
        $service->record($this->debt, 5000, CarbonImmutable::today(), Payment::RECEIVED_BY_SCHOOL, $this->viewer); // not money yet
    }

    public function test_statement_keeps_negotiated_and_received_apart_and_splits_who_received(): void
    {
        $this->octoberActivity();

        $s = app(SchoolStatementService::class)->forMonth($this->schoolA->id, CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(0, $s['negotiated_cents']);
        $this->assertSame(60000, $s['received_office_cents']);
        $this->assertSame(30000, $s['received_school_cents']);
        $this->assertSame(90000, $s['received_cents']);
        $this->assertCount(2, $s['receipts']);

        $other = app(SchoolStatementService::class)->forMonth($this->schoolB->id, CarbonImmutable::parse('2026-10-01'));
        $this->assertSame(0, $other['received_cents']);
    }

    public function test_portal_statement_page_and_csv_are_limited_to_the_users_schools(): void
    {
        $this->octoberActivity();
        $this->actingAs($this->viewer);

        Livewire::test(Statement::class)
            ->assertSee('R$ 900,00')
            ->assertSee('Aluno Gama')
            ->set('schoolId', $this->schoolB->id) // tampered Livewire state
            ->assertDontSee('Aluno Gama');

        $csv = $this->get(route('school-statements.csv', ['school' => $this->schoolA->id, 'month' => '2026-10']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Total recebido";900,00', $csv);
        $this->assertStringContainsString('"Aluno Gama";ERP-77;Escola;Pagamento;300,00', $csv);

        $this->get(route('school-statements.csv', ['school' => $this->schoolB->id, 'month' => '2026-10']))->assertForbidden();

        // PDF: same data and rules as the CSV.
        $pdf = $this->get(route('school-statements.pdf', ['school' => $this->schoolA->id, 'month' => '2026-10']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->get(route('school-statements.pdf', ['school' => $this->schoolB->id, 'month' => '2026-10']))->assertForbidden();
        $this->actingAs($this->user('collector'))
            ->get(route('school-statements.csv', ['school' => $this->schoolA->id, 'month' => '2026-10']))->assertForbidden();
    }
}
