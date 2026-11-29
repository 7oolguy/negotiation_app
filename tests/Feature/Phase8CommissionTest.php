<?php

namespace Tests\Feature;

use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoiceLine;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\PaymentCharge;
use App\Models\School;
use App\Models\SchoolPaymentAccount;
use App\Models\Student;
use App\Models\User;
use App\Payments\Providers\FakePaymentProvider;
use App\Services\AttributionService;
use App\Services\ChargeService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\MonthlyClosingService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Fictional rates (10%) used only to exercise the math; real rates are contract-specific. */
class Phase8CommissionTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private CommercialContract $contract;

    private User $finance;

    private User $collector;

    private AttributionService $attribution;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.providers.fake.webhook_secret' => 'test-secret']);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $this->school = School::factory()->create();
        $this->contract = CommercialContract::create(['school_id' => $this->school->id, 'reference_code' => 'CT-1', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($this->contract, ['rate_type' => 'percentage', 'rate_bps' => 1000]);

        $this->finance = $this->user('finance');
        $this->collector = $this->user('collector');
        $this->attribution = app(AttributionService::class);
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

    /** Debt of R$ 1.000,00 in one installment, with one documented contact. */
    private function debtWithContact(): array
    {
        $guardian = Guardian::create(['school_id' => $this->school->id, 'name' => 'Resp', 'document' => fake()->unique()->numerify('###########'), 'document_type' => 'cpf']);
        $student = Student::create(['school_id' => $this->school->id, 'name' => 'Aluno', 'enrollment_code' => fake()->unique()->numerify('RA-#####'), 'status' => 'active']);
        $debt = Debt::create(['school_id' => $this->school->id, 'student_id' => $student->id, 'guardian_id' => $guardian->id,
            'principal_cents' => 100000, 'status' => Debt::STATUS_ACTIVE_COLLECTION]);
        $debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        $action = app(DebtLifecycleService::class)->logAction($debt, [
            'channel' => CollectionAction::CHANNEL_WHATSAPP, 'outcome' => 'promise_to_pay', 'acted_at' => now()->subDay(),
        ], $this->collector);

        return [$debt, $action];
    }

    private function pay(Debt $debt, int $amount, string $tx): PaymentCharge
    {
        $account = SchoolPaymentAccount::firstOrCreate(['provider' => 'fake', 'provider_account_ref' => 'acc'], [
            'school_id' => $this->school->id, 'beneficiary_name' => 'Escola', 'beneficiary_document' => '00000000000191',
            'verification_status' => SchoolPaymentAccount::STATUS_VERIFIED,
        ]);
        $charge = app(ChargeService::class)->issue($account, [['debt' => $debt, 'amount_cents' => $amount]], 'pix', CarbonImmutable::today()->addDay(), $this->user('manager'));
        $this->webhook(['id' => "evt_{$tx}", 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => $tx, 'amount_cents' => $amount]);

        return $charge;
    }

    private function refund(PaymentCharge $charge, string $parentTx, int $amount, string $id): void
    {
        $this->webhook(['id' => "evt_{$id}", 'type' => 'payment_refunded', 'charge_id' => $charge->provider_charge_id,
            'transaction_id' => $id, 'parent_transaction_id' => $parentTx, 'amount_cents' => $amount]);
    }

    private function webhook(array $data): void
    {
        $body = json_encode($data);
        $this->call('POST', route('webhooks.payments', 'fake'), server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => FakePaymentProvider::sign($body),
        ], content: $body)->assertOk();
    }

    private function attribute(Debt $debt, CollectionAction $action, ?int $eligible = null): CommissionEntry
    {
        $decision = AttributionDecision::where('debt_id', $debt->id)->where('status', 'pending')->firstOrFail();
        $this->attribution->decide($decision, true, $this->finance, 'Contato documentado antes do pagamento.', [$action->id], $eligible);

        return CommissionEntry::where('attribution_decision_id', $decision->id)->where('type', 'commission')->sole();
    }

    public function test_every_recovery_waits_for_manual_review_and_earns_nothing_until_decided(): void
    {
        [$debt] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');

        $decision = AttributionDecision::sole();
        $this->assertSame(AttributionDecision::STATUS_PENDING, $decision->status);
        $this->assertSame(0, CommissionEntry::count());

        $this->attribution->decide($decision, false, $this->finance, 'Pagamento espontâneo, sem relação com a cobrança.');
        $this->assertSame(AttributionDecision::STATUS_NOT_ATTRIBUTED, $decision->refresh()->status);
        $this->assertSame(0, CommissionEntry::count());
    }

    public function test_attribution_requires_finance_and_evidence_from_this_debt_before_payment(): void
    {
        [$debt, $action] = $this->debtWithContact();
        [$otherDebt, $otherAction] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');
        $decision = AttributionDecision::sole();

        $this->assertThrows(fn () => $this->attribution->decide($decision, true, $this->collector, 'x', [$action->id]), DomainException::class, 'financeiro');
        $this->assertThrows(fn () => $this->attribution->decide($decision, true, $this->finance, 'x', []), DomainException::class, 'Cite ao menos');
        $this->assertThrows(fn () => $this->attribution->decide($decision, true, $this->finance, 'x', [$otherAction->id]), DomainException::class, 'Cite ao menos');

        $late = app(DebtLifecycleService::class)->logAction($debt, ['channel' => 'phone', 'outcome' => 'contacted', 'acted_at' => now()->addHour()], $this->collector);
        $this->assertThrows(fn () => $this->attribution->decide($decision, true, $this->finance, 'x', [$late->id]), DomainException::class, 'antes do pagamento');

        $this->assertSame(0, CommissionEntry::count());
    }

    public function test_commission_uses_the_contract_version_of_the_payment_date_and_rounds_down(): void
    {
        [$debt, $action] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');

        $entry = $this->attribute($debt, $action, 33333);

        $this->assertSame(33333, $entry->base_cents);
        $this->assertSame(1000, $entry->rate_bps);
        $this->assertSame(3333, $entry->amount_cents); // floor(3333.3)
        $versionId = $entry->contract_version_id;

        // A later contract version does not touch the approved calculation.
        app(ContractVersioningService::class)->createVersion($this->contract, ['rate_type' => 'percentage', 'rate_bps' => 2000]);
        $this->assertSame(3333, $entry->fresh()->amount_cents);
        $this->assertSame($versionId, $entry->fresh()->contract_version_id);

        $this->assertThrows(fn () => $entry->update(['amount_cents' => 1]), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);
    }

    public function test_calculation_is_blocked_without_a_percentage_rate(): void
    {
        app(ContractVersioningService::class)->createVersion($this->contract, ['rate_type' => 'tiered']);
        [$debt, $action] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');

        $this->assertThrows(
            fn () => $this->attribution->decide(AttributionDecision::sole(), true, $this->finance, 'x', [$action->id]),
            DomainException::class,
            'cálculo bloqueado',
        );
        $this->assertSame(AttributionDecision::STATUS_PENDING, AttributionDecision::sole()->status);
    }

    public function test_refunds_reverse_commission_proportionally_and_a_full_refund_nets_zero(): void
    {
        [$debt, $action] = $this->debtWithContact();
        $charge = $this->pay($debt, 100000, 'tx_1');
        $entry = $this->attribute($debt, $action); // base 100000 → 10000

        $this->refund($charge, 'tx_1', 30000, 'rf_1');
        $this->assertSame(-3000, (int) $entry->reversals()->sum('amount_cents'));

        $this->refund($charge, 'tx_1', 70000, 'rf_2');
        $this->assertSame(0, (int) CommissionEntry::sum('amount_cents'));
        $this->assertSame(0, (int) CommissionEntry::sum('base_cents'));
        $this->assertSame(2, $entry->reversals()->count());
    }

    public function test_disputed_commission_is_held_until_resolved(): void
    {
        [$debt, $action] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');
        $entry = $this->attribute($debt, $action);

        $viewer = $this->user('school_viewer', $this->school);
        $dispute = $this->attribution->openDispute($entry, 'Responsável pagou direto, sem contato.', $viewer);
        $this->assertThrows(fn () => $this->attribution->resolveDispute($dispute, true, 'x', $viewer), DomainException::class);

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $closing = app(MonthlyClosingService::class);
        $this->assertNull($closing->close($this->school, CarbonImmutable::parse('2026-10-01'), $this->finance)); // held

        $this->attribution->resolveDispute($dispute, true, 'Contato comprovado por WhatsApp.', $this->finance);
        $this->travelTo(CarbonImmutable::parse('2026-12-03'));
        $november = $closing->close($this->school, CarbonImmutable::parse('2026-11-01'), $this->finance);

        $this->assertSame(10000, $november->total_cents); // picked up by the next closing
    }

    public function test_cancelled_dispute_after_invoicing_becomes_a_credit_on_the_next_invoice(): void
    {
        [$debt, $action] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');
        $entry = $this->attribute($debt, $action);

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $closing = app(MonthlyClosingService::class);
        $october = $closing->close($this->school, CarbonImmutable::parse('2026-10-01'), $this->finance);
        $this->assertSame(10000, $october->total_cents);

        $dispute = $this->attribution->openDispute($entry, 'Cobrança indevida.', $this->finance);
        $this->attribution->resolveDispute($dispute, false, 'Pagamento anterior à atribuição.', $this->finance);

        $this->travelTo(CarbonImmutable::parse('2026-12-03'));
        $november = $closing->close($this->school, CarbonImmutable::parse('2026-11-01'), $this->finance);

        $this->assertSame(-10000, $november->total_cents);
        $this->assertSame(10000, $october->fresh()->total_cents); // issued invoice untouched
    }

    public function test_monthly_closing_is_retry_safe_and_never_invoices_an_entry_twice(): void
    {
        [$debt, $action] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');
        $this->attribute($debt, $action);

        $closing = app(MonthlyClosingService::class);
        $this->assertThrows(fn () => $closing->close($this->school, CarbonImmutable::parse('2026-10-01'), $this->finance), DomainException::class, 'encerrados');

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $this->assertThrows(fn () => $closing->close($this->school, CarbonImmutable::parse('2026-10-01'), $this->collector), DomainException::class);

        $first = $closing->close($this->school, CarbonImmutable::parse('2026-10-01'), $this->finance);
        $retry = $closing->close($this->school, CarbonImmutable::parse('2026-10-01'), $this->finance);

        $this->assertTrue($first->is($retry));
        $this->assertSame(1, CommissionInvoiceLine::count());

        $this->travelTo(CarbonImmutable::parse('2026-12-03'));
        $this->assertNull($closing->close($this->school, CarbonImmutable::parse('2026-11-01'), $this->finance));
        $this->assertSame(1, CommissionInvoiceLine::count());
    }

    public function test_school_cannot_dispute_another_schools_commission(): void
    {
        [$debt, $action] = $this->debtWithContact();
        $this->pay($debt, 100000, 'tx_1');
        $entry = $this->attribute($debt, $action);

        $otherViewer = $this->user('school_viewer', School::factory()->create());
        $this->assertThrows(fn () => $this->attribution->openDispute($entry, 'x', $otherViewer), DomainException::class);
        $this->assertSame(0, CommissionDispute::count());
    }
}
