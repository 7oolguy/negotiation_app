<?php

namespace Tests\Feature;

use App\Filament\Resources\AttributionDecisions\Pages\ListAttributionDecisions;
use App\Filament\Resources\CommissionEntries\Pages\ListCommissionEntries;
use App\Filament\Resources\CommissionInvoices\Pages\ListCommissionInvoices;
use App\Filament\Resources\CommissionInvoices\Pages\ViewCommissionInvoice;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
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
use Filament\Actions\Testing\TestAction;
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
        foreach ([$this->user('collector'), $this->user('school_viewer', $this->school)] as $user) {
            $this->actingAs($user);
            Livewire::test(ListAttributionDecisions::class)->assertForbidden();
            Livewire::test(ListCommissionEntries::class)->assertForbidden();
            Livewire::test(ListCommissionInvoices::class)->assertForbidden();
        }
    }

    public function test_finance_attributes_from_the_queue_and_manages_a_dispute_in_the_ledger(): void
    {
        $this->actingAs($this->finance);
        $decision = AttributionDecision::sole();

        Livewire::test(ListAttributionDecisions::class)
            ->assertCanSeeTableRecords([$decision])
            ->callAction(TestAction::make('attribute')->table($decision), data: [
                'collection_action_ids' => [(string) $this->action->id],
                'eligible_cents' => 100000,
                'reason' => 'Promessa de pagamento registrada dois dias antes.',
            ])
            ->assertNotified('Recuperação atribuída');

        $entry = CommissionEntry::sole();
        $this->assertSame(10000, $entry->amount_cents);
        $this->assertTrue($decision->refresh()->evidence->contains($this->action));

        Livewire::test(ListCommissionEntries::class)
            ->callAction(TestAction::make('dispute')->table($entry), data: ['reason' => 'Escola alega pagamento espontâneo.'])
            ->assertNotified('Contestação aberta');
        $this->assertTrue($entry->hasOpenDispute());

        Livewire::test(ListCommissionEntries::class)
            ->callAction(TestAction::make('uphold')->table($entry->fresh()), data: ['resolution' => 'Ligação gravada comprova o contato.'])
            ->assertNotified('Contestação resolvida');
        $this->assertSame(CommissionDispute::STATUS_UPHELD, CommissionDispute::sole()->status);

        // "Contestadas" filter: only entries with an open dispute.
        $other = $this->attributeAnotherPayment();
        $this->attributionDispute($other);
        Livewire::test(ListCommissionEntries::class)
            ->filterTable('disputed', true)
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$entry])
            ->filterTable('disputed', false)
            ->assertCanSeeTableRecords([$entry])
            ->assertCanNotSeeTableRecords([$other]);
    }

    /** Second recovered payment on a new debt, attributed; returns its commission entry. */
    private function attributeAnotherPayment(): CommissionEntry
    {
        $debt = Debt::create(['school_id' => $this->school->id, 'student_id' => $this->debt->student_id, 'guardian_id' => $this->debt->guardian_id,
            'principal_cents' => 50000, 'status' => Debt::STATUS_ACTIVE_COLLECTION]);
        $action = app(DebtLifecycleService::class)->logAction($debt, ['channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'contacted', 'acted_at' => now()->subDays(2)], $this->finance);
        $service = app(PaymentReconciliationService::class);
        $service->verifyExternalReport($service->reportExternalPayment($debt, 50000, CarbonImmutable::yesterday(), $this->finance), 50000, $this->finance, 'Ok.');
        $decision = AttributionDecision::where('debt_id', $debt->id)->sole();
        app(AttributionService::class)->decide($decision, true, $this->finance, 'Contato.', [$action->id]);

        return CommissionEntry::where('attribution_decision_id', $decision->id)->sole();
    }

    private function attributionDispute(CommissionEntry $entry): void
    {
        app(AttributionService::class)->openDispute($entry, 'Em análise.', $this->finance);
    }

    public function test_finance_closes_the_month_and_exports_csv(): void
    {
        $this->actingAs($this->finance);
        Livewire::test(ListAttributionDecisions::class)
            ->callAction(TestAction::make('attribute')->table(AttributionDecision::sole()), data: [
                'collection_action_ids' => [(string) $this->action->id], 'eligible_cents' => 100000, 'reason' => 'Contato documentado.',
            ]);

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));

        Livewire::test(ListCommissionInvoices::class)
            ->callAction('closeMonth', data: ['school_id' => $this->school->id, 'month' => '2026-10-01'])
            ->assertNotified('Mês fechado');

        $invoice = CommissionInvoice::sole();
        $this->assertSame(10000, $invoice->total_cents);
        Livewire::test(ViewCommissionInvoice::class, ['record' => $invoice->getRouteKey()])->assertOk();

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
