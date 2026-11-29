<?php

namespace Tests\Feature;

use App\Livewire\App\Finance\Attributions;
use App\Livewire\App\Finance\Commissions;
use App\Livewire\App\Finance\Invoices\Index as Invoices;
use App\Livewire\App\Finance\Invoices\Show as InvoiceShow;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AttributionService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase8CommissionUiTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Debt $debt;

    private CollectionAction $action;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $this->school = School::factory()->create(['name' => 'Escola Alfa']);
        $contract = CommercialContract::create(['school_id' => $this->school->id, 'reference_code' => 'CT-1', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['rate_type' => 'percentage', 'rate_bps' => 1000]);

        $guardian = Guardian::create(['school_id' => $this->school->id, 'name' => 'Resp', 'document' => '12345678901', 'document_type' => 'cpf']);
        $student = Student::create(['school_id' => $this->school->id, 'name' => 'Aluno Beta', 'enrollment_code' => 'RA-1', 'status' => 'active']);
        $this->debt = Debt::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'guardian_id' => $guardian->id,
            'principal_cents' => 100000, 'status' => Debt::STATUS_ACTIVE_COLLECTION]);
        $this->debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        $this->finance = $this->user('finance');
        $this->action = app(DebtLifecycleService::class)->logAction($this->debt, [
            'channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'promise_to_pay', 'acted_at' => now()->subDays(3),
        ], $this->user('collector'));

        // Payment confirmed by finance (external), 2 days after the contact.
        $service = app(PaymentReconciliationService::class);
        $service->verifyExternalReport(
            $service->reportExternalPayment($this->debt, 100000, CarbonImmutable::yesterday(), $this->finance),
            100000, $this->finance, 'Extrato conferido.',
        );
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

    public function test_finance_screens_are_closed_to_collectors_and_schools(): void
    {
        $invoice = CommissionInvoice::create(['school_id' => $this->school->id, 'period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'total_cents' => 0]);

        // Components checked directly (not only through the area middleware).
        foreach ([$this->user('collector'), $this->user('school_viewer', $this->school)] as $user) {
            $this->actingAs($user);
            Livewire::test(Attributions::class)->assertForbidden();
            Livewire::test(Commissions::class)->assertForbidden();
            Livewire::test(Invoices::class)->assertForbidden();
            Livewire::test(InvoiceShow::class, ['invoice' => $invoice])->assertForbidden();
        }
    }

    // Attribution from the queue and dispute handling in the ledger: WebFinanceTest.

    public function test_finance_closes_the_month_and_exports_csv(): void
    {
        $this->actingAs($this->finance);
        app(AttributionService::class)->decide(AttributionDecision::sole(), true, $this->finance, 'Contato documentado.', [$this->action->id]);

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));

        Livewire::test(Invoices::class)
            ->call('show', 'close')
            ->set('schoolId', (string) $this->school->id)->set('month', '2026-10-01')
            ->call('closeMonth')
            ->assertSee('Mês fechado');

        $invoice = CommissionInvoice::sole();
        $this->assertSame(10000, $invoice->total_cents);
        $this->get(route('app.finance.invoices.show', $invoice))->assertOk();

        $csv = $this->get(route('commission-invoices.csv', $invoice))->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('"Escola Alfa";10/2026', $csv);
        $this->assertStringContainsString('"Aluno Beta";Comissão;1000,00;10,00;100,00', $csv);

        $this->assertStringStartsWith('%PDF-', $this->get(route('commission-invoices.pdf', $invoice))->assertOk()->getContent());

        $this->actingAs($this->user('collector'));
        $this->get(route('commission-invoices.csv', $invoice))->assertForbidden();
        $this->get(route('commission-invoices.pdf', $invoice))->assertForbidden();
    }
}
