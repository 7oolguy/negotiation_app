<?php

namespace Tests\Feature;

use App\Livewire\App\Finance\Attributions;
use App\Livewire\App\Finance\Commissions;
use App\Livewire\App\Finance\ExternalPayments;
use App\Livewire\App\Finance\Invoices\Index as Invoices;
use App\Livewire\App\Finance\Invoices\Show as InvoiceShow;
use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\AttributionService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 5 of the web app: finance queues, commission ledger and invoices under /app/financeiro. */
class WebFinanceTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['/app/financeiro/atribuicoes', '/app/financeiro/pagamentos-diretos', '/app/financeiro/comissoes', '/app/financeiro/faturas'];

    private School $school;

    private User $finance;

    private Debt $debt;

    private CollectionAction $action;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));
        Storage::fake('private');

        $this->school = School::factory()->create(['name' => 'Escola Alfa']);
        $contract = CommercialContract::create(['school_id' => $this->school->id, 'reference_code' => 'CT-1', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['rate_type' => 'percentage', 'rate_bps' => 1000]);

        $this->finance = $this->user('finance', 'Fin Ana');
        $this->debt = $this->debt('Aluno Beta');
        $this->action = $this->logAction($this->debt, 3);
    }

    private function user(string $role, string $name, ?School $school = null): User
    {
        $user = tap(User::factory()->create(['name' => $name]))->assignRole($role);
        $school && $user->schools()->attach($school);

        return $user;
    }

    private function debt(string $student): Debt
    {
        return Debt::create([
            'school_id' => $this->school->id,
            'student_id' => Student::create(['school_id' => $this->school->id, 'name' => $student, 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $this->school->id, 'name' => "Resp de {$student}", 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
    }

    private function logAction(Debt $debt, int $daysAgo): CollectionAction
    {
        return app(DebtLifecycleService::class)->logAction($debt, [
            'channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'promise_to_pay', 'acted_at' => now()->subDays($daysAgo),
        ], $this->user('collector', 'Cob '.uniqid()));
    }

    private function report(Debt $debt, int $cents = 100000, array $extra = []): ExternalPaymentReport
    {
        return app(PaymentReconciliationService::class)->reportExternalPayment($debt, $cents, CarbonImmutable::yesterday(), $this->finance, $extra);
    }

    /** Verified external payment: creates the pending attribution decision for $debt. */
    private function recovered(Debt $debt, int $cents = 100000): AttributionDecision
    {
        app(PaymentReconciliationService::class)->verifyExternalReport($this->report($debt, $cents), $cents, $this->finance, 'Extrato conferido.');

        return AttributionDecision::where('debt_id', $debt->id)->sole();
    }

    private function attributed(Debt $debt, CollectionAction $action): CommissionEntry
    {
        $decision = $this->recovered($debt);
        app(AttributionService::class)->decide($decision, true, $this->finance, 'Contato documentado.', [$action->id]);

        return CommissionEntry::where('attribution_decision_id', $decision->id)->sole();
    }

    public function test_only_finance_roles_reach_the_finance_screens(): void
    {
        foreach ([$this->user('collector', 'Cob'), $this->user('legal', 'Adv')] as $user) {
            $this->actingAs($user);
            foreach (self::PAGES as $page) {
                $this->get($page)->assertForbidden();
            }
            Livewire::test(Attributions::class)->assertForbidden();
            Livewire::test(ExternalPayments::class)->assertForbidden();
            Livewire::test(Commissions::class)->assertForbidden();
            Livewire::test(Invoices::class)->assertForbidden();
            $this->get('/app')->assertDontSee('Fila de atribuição')->assertDontSee('Livro de comissões');
        }

        // School users never enter the staff area (sent to their portal).
        $this->actingAs($this->user('school_viewer', 'Esc', $this->school));
        foreach (self::PAGES as $page) {
            $this->get($page)->assertRedirect('/portal');
        }

        foreach ([$this->finance, $this->user('manager', 'Ger')] as $user) {
            $this->actingAs($user);
            foreach (self::PAGES as $page) {
                $this->get($page)->assertOk();
            }
            // Sidebar group plus the home card now opening the web app instead of Filament.
            $this->get('/app')->assertSee('Financeiro')->assertSee('Pagamentos diretos')->assertSee('Faturas de comissão')
                ->assertSee(route('app.finance.attributions'))->assertDontSee('/admin/attribution-decisions');
        }
    }

    public function test_finance_attributes_a_recovery_with_the_base_typed_in_reais(): void
    {
        $decision = $this->recovered($this->debt);
        $foreignAction = $this->logAction($this->debt('Aluno Gama'), 2);
        $this->actingAs($this->finance);

        $page = Livewire::test(Attributions::class)
            ->assertSee('Aluno Beta')
            ->call('show', "attribute:{$decision->id}")
            ->assertSet('eligible', '1.000,00')
            ->assertSee('Ações de cobrança que embasam a atribuição');

        // Invalid money is a validation error; nothing reaches the service.
        $page->set('actionIds', [(string) $this->action->id])->set('eligible', 'abc')->set('reason', 'Contato.')
            ->call('attribute', $decision->id)->assertHasErrors('eligible');

        // Base above the net amount: the service refuses, shown on the page.
        $page->set('eligible', '1.000,01')->call('attribute', $decision->id)
            ->assertSet('flash.tone', 'danger')->assertSee('A base de comissão deve ser positiva e no máximo o valor recebido.');

        // Forged evidence: an action of another debt is refused by the service.
        $page->set('eligible', '500,00')->set('actionIds', [(string) $foreignAction->id])->call('attribute', $decision->id)
            ->assertSee('Cite ao menos uma ação de cobrança desta dívida');
        $this->assertSame(AttributionDecision::STATUS_PENDING, $decision->refresh()->status);

        $page->set('actionIds', [(string) $this->action->id])->call('attribute', $decision->id)
            ->assertHasNoErrors()->assertSet('flash.tone', 'success')->assertSet('form', null);

        $entry = CommissionEntry::sole();
        $this->assertSame(50000, $entry->base_cents);
        $this->assertSame(5000, $entry->amount_cents);
        $this->assertTrue($decision->refresh()->evidence->contains($this->action));
        $this->assertSame($this->finance->id, $decision->decided_by);

        // Already decided (stale page) and unknown ids.
        $page->set('reason', 'De novo.')->call('notAttribute', $decision->id)->assertSee('Esta atribuição já foi decidida.');
        Livewire::test(Attributions::class)->set('reason', 'x')->call('notAttribute', 999999)->assertNotFound();
        Livewire::test(Attributions::class)->call('show', 'attribute:999999')->assertNotFound();

        // Default filter is the pending queue; '' shows everything.
        Livewire::test(Attributions::class)->assertDontSee('Aluno Beta')->set('status', '')->assertSee('Aluno Beta');
    }

    public function test_finance_marks_a_recovery_as_not_attributed(): void
    {
        $decision = $this->recovered($this->debt);
        $this->actingAs($this->finance);

        Livewire::test(Attributions::class)
            ->call('show', "reject:{$decision->id}")
            ->call('notAttribute', $decision->id)->assertHasErrors('reason')
            ->set('reason', 'Pagamento espontâneo.')->call('notAttribute', $decision->id)
            ->assertSee('Marcado como não atribuído.');

        $this->assertSame(AttributionDecision::STATUS_NOT_ATTRIBUTED, $decision->refresh()->status);
        $this->assertSame(0, CommissionEntry::count());
    }

    public function test_finance_verifies_and_rejects_direct_payments(): void
    {
        Storage::disk('private')->put('external/receipt.pdf', 'pdf');
        $report = $this->report($this->debt, 100000, ['evidence_path' => 'external/receipt.pdf', 'payment_method' => 'pix']);
        $other = $this->report($this->debt('Aluno Gama'), 30000);
        $this->actingAs($this->finance);

        $page = Livewire::test(ExternalPayments::class)
            ->assertSee(route('external-payments.evidence', $report))
            ->call('show', "verify:{$report->id}")
            ->assertSet('amount', '1.000,00')
            ->set('amount', '0')->set('notes', 'Extrato.')->call('verify', $report->id)->assertHasErrors('amount')
            ->set('amount', '1.000,00')->call('verify', $report->id)
            ->assertSee('Pagamento externo verificado.');

        $this->assertSame(ExternalPaymentReport::STATUS_VERIFIED, $report->refresh()->status);
        $this->assertSame(100000, $report->verified_amount_cents);
        $this->assertSame(Debt::STATUS_SETTLED, $this->debt->refresh()->status);
        $this->get(route('external-payments.evidence', $report))->assertOk();

        // Already analysed (stale page): service message, nothing changes.
        $page->set('amount', '10,00')->set('notes', 'x')->call('verify', $report->id)->assertSee('Este relato já foi analisado.');

        $page->call('show', "reject:{$other->id}")->call('reject', $other->id)->assertHasErrors('notes')
            ->set('notes', 'Crédito não encontrado no extrato.')->call('reject', $other->id)->assertSee('Relato reprovado.');
        $this->assertSame(ExternalPaymentReport::STATUS_REJECTED, $other->refresh()->status);

        Livewire::test(ExternalPayments::class)->set('notes', 'x')->call('reject', 999999)->assertNotFound();
    }

    public function test_finance_handles_disputes_in_the_ledger(): void
    {
        $entry = $this->attributed($this->debt, $this->action);
        $otherDebt = $this->debt('Aluno Gama');
        $other = $this->attributed($otherDebt, $this->logAction($otherDebt, 2));
        $this->actingAs($this->finance);

        $page = Livewire::test(Commissions::class)
            ->call('show', "dispute:{$entry->id}")
            ->call('dispute', $entry->id)->assertHasErrors('notes')
            ->set('notes', 'Escola alega pagamento espontâneo.')->call('dispute', $entry->id)
            ->assertSee('Contestação aberta.')->assertSee('Contestada (retida)');
        $this->assertTrue($entry->hasOpenDispute());

        // A second dispute on the same entry is refused by the service.
        $page->set('notes', 'De novo.')->call('dispute', $entry->id)->assertSee('Já existe uma contestação aberta para esta comissão.');

        // "Contestadas" filter.
        $page->set('disputed', '1')->assertSee('Aluno Beta')->assertDontSee('Aluno Gama')
            ->set('disputed', '0')->assertSee('Aluno Gama')->assertDontSee('Aluno Beta')
            ->set('disputed', '');

        $page->call('show', "uphold:{$entry->id}")->assertSee('Escola alega pagamento espontâneo.')
            ->set('notes', 'Ligação gravada comprova o contato.')->call('resolve', $entry->id, true)
            ->assertSee('Contestação resolvida.');
        $this->assertSame(CommissionDispute::STATUS_UPHELD, $entry->disputes()->sole()->status);

        // Cancel: a reversal entry zeroes the commission.
        app(AttributionService::class)->openDispute($other, 'Em análise.', $this->finance);
        $page->call('show', "cancel:{$other->id}")->set('notes', 'Procedente.')->call('resolve', $other->id, false)->assertSee('Contestação resolvida.');
        $reversal = CommissionEntry::where('reverses_entry_id', $other->id)->sole();
        $this->assertSame(-$other->amount_cents, $reversal->amount_cents);

        // Reversals cannot be contested; resolving with nothing open is reported; unknown ids 404.
        $page->set('notes', 'x')->call('dispute', $reversal->id)->assertSee('Somente lançamentos de comissão podem ser contestados.');
        $page->set('notes', 'x')->call('resolve', $entry->id, false)->assertSee('Esta contestação já foi resolvida.');
        $this->assertSame(0, CommissionEntry::where('reverses_entry_id', $entry->id)->count());
        Livewire::test(Commissions::class)->set('notes', 'x')->call('dispute', 999999)->assertNotFound();

        // School filter.
        $alien = School::factory()->create(['name' => 'Escola Zeta']);
        Livewire::test(Commissions::class)->set('schoolId', (string) $alien->id)->assertSee('Nenhum lançamento encontrado.');
    }

    public function test_finance_closes_the_month_and_retry_returns_the_same_invoice(): void
    {
        $this->attributed($this->debt, $this->action);
        $this->actingAs($this->finance);

        // October has not ended yet: the service refuses.
        $page = Livewire::test(Invoices::class)
            ->call('show', 'close')
            ->set('schoolId', (string) $this->school->id)->set('month', '2026-10-01')->call('closeMonth')
            ->assertSee('Só é possível fechar meses já encerrados.');
        $this->assertSame(0, CommissionInvoice::count());

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));

        $page = Livewire::test(Invoices::class)
            ->call('show', 'close')
            ->assertSet('month', '2026-10-01')
            ->call('closeMonth')->assertHasErrors('schoolId')
            ->set('schoolId', (string) $this->school->id)->call('closeMonth');

        $invoice = CommissionInvoice::sole();
        $this->assertSame(10000, $invoice->total_cents);
        $page->assertSee("Mês fechado: fatura #{$invoice->id} gerada.")
            ->assertSee(route('commission-invoices.csv', $invoice))->assertSee(route('commission-invoices.pdf', $invoice));

        // Retry: same invoice, nothing duplicated.
        $page->call('show', 'close')->set('schoolId', (string) $this->school->id)->call('closeMonth')
            ->assertSee("Mês fechado: fatura #{$invoice->id} gerada.");
        $this->assertSame(1, CommissionInvoice::count());

        // Nothing left for another school.
        $empty = School::factory()->create(['name' => 'Escola Vazia']);
        $page->call('show', 'close')->set('schoolId', (string) $empty->id)->call('closeMonth')->assertSee('Nada a faturar');

        $this->get(route('app.finance.invoices.show', $invoice))->assertOk()
            ->assertSee('Escola Alfa')->assertSee('10/2026')->assertSee('Aluno Beta')->assertSee('R$ 100,00')
            ->assertSee(route('commission-invoices.csv', $invoice));
        $this->get(route('commission-invoices.csv', $invoice))->assertOk();

        // Collectors and even the invoice's own school users stay out of the staff screen.
        $this->actingAs($this->user('collector', 'Cob'));
        $this->get(route('app.finance.invoices.show', $invoice))->assertForbidden();
        Livewire::test(InvoiceShow::class, ['invoice' => $invoice])->assertForbidden();
        $this->actingAs($this->user('school_viewer', 'Esc', $this->school));
        $this->get(route('app.finance.invoices.show', $invoice))->assertRedirect('/portal');
    }
}
