<?php

namespace Tests\Feature;

use App\Models\Agreement;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
use App\Models\Guardian;
use App\Models\PaymentAllocation;
use App\Models\PaymentCharge;
use App\Models\PaymentTransaction;
use App\Models\ProviderWebhookEvent;
use App\Models\School;
use App\Models\SchoolPaymentAccount;
use App\Models\Student;
use App\Models\User;
use App\Payments\Providers\FakePaymentProvider;
use App\Services\AgreementService;
use App\Services\ChargeService;
use App\Services\ContractVersioningService;
use App\Services\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase7PaymentsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private Guardian $guardian;

    private SchoolPaymentAccount $account;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.providers.fake.webhook_secret' => 'test-secret']);

        $this->school = School::factory()->create();
        $this->guardian = Guardian::create([
            'school_id' => $this->school->id,
            'name' => 'Responsável Teste',
            'document' => '12345678901',
            'document_type' => 'cpf',
        ]);
        $this->account = SchoolPaymentAccount::create([
            'school_id' => $this->school->id,
            'provider' => 'fake',
            'provider_account_ref' => 'acc_test',
            'beneficiary_name' => 'Escola Teste',
            'beneficiary_document' => '00000000000191',
            'verification_status' => SchoolPaymentAccount::STATUS_VERIFIED,
        ]);
        $this->operator = $this->user('manager');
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

    /** Debt of R$ 2.000,00 in two original installments of R$ 1.000,00. */
    private function debt(array $overrides = []): Debt
    {
        $student = Student::create([
            'school_id' => $this->school->id,
            'name' => 'Aluno '.fake()->firstName(),
            'enrollment_code' => 'RA-'.fake()->unique()->numerify('#####'),
            'status' => 'active',
        ]);

        $debt = Debt::create([
            'school_id' => $this->school->id,
            'student_id' => $student->id,
            'guardian_id' => $this->guardian->id,
            'external_reference' => 'ERP-'.fake()->unique()->numerify('#####'),
            'principal_cents' => 200000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
            ...$overrides,
        ]);

        foreach ([1, 2] as $n) {
            $debt->installments()->create([
                'installment_number' => $n,
                'due_date' => now()->subMonths(3 - $n)->toDateString(),
                'principal_cents' => 100000,
            ]);
        }

        return $debt;
    }

    private function charge(array $items, string $method = PaymentCharge::METHOD_PIX): PaymentCharge
    {
        return app(ChargeService::class)->issue($this->account, $items, $method, CarbonImmutable::today()->addDays(3), $this->operator);
    }

    private function webhook(array $data, ?string $signature = null): TestResponse
    {
        $body = json_encode($data);

        return $this->call('POST', route('webhooks.payments', 'fake'), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_FAKE_SIGNATURE' => $signature ?? FakePaymentProvider::sign($body),
        ], content: $body);
    }

    private function paid(PaymentCharge $charge, int $amount, string $txId, string $eventId, string $type = 'payment_confirmed'): TestResponse
    {
        return $this->webhook([
            'id' => $eventId,
            'type' => $type,
            'charge_id' => $charge->provider_charge_id,
            'transaction_id' => $txId,
            'amount_cents' => $amount,
            'fee_cents' => 99,
            'occurred_at' => now()->toIso8601String(),
        ]);
    }

    public function test_unsigned_or_forged_webhooks_are_rejected_and_not_stored(): void
    {
        $this->webhook(['id' => 'evt_1', 'type' => 'payment_confirmed'], 'forged')->assertUnauthorized();

        config(['payments.providers.fake.webhook_secret' => null]); // fail closed without a secret
        $this->webhook(['id' => 'evt_2', 'type' => 'payment_confirmed'], FakePaymentProvider::sign('{}', ''))->assertUnauthorized();

        $this->assertSame(0, ProviderWebhookEvent::count());
    }

    public function test_charges_only_target_verified_accounts_of_the_debt_school(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);

        $this->assertSame(PaymentCharge::STATUS_CREATED, $charge->status);
        $this->assertNotNull($charge->pix_copy_paste);
        $this->assertSame(0, PaymentTransaction::count()); // issued is not paid

        $this->account->update(['verification_status' => SchoolPaymentAccount::STATUS_PENDING]);
        $this->assertThrows(fn () => $this->charge([['debt' => $debt, 'amount_cents' => 1000]]), DomainException::class, 'não foi verificada');

        $this->account->update(['verification_status' => SchoolPaymentAccount::STATUS_VERIFIED, 'school_id' => School::factory()->create()->id]);
        $this->assertThrows(fn () => $this->charge([['debt' => $debt, 'amount_cents' => 1000]]), DomainException::class, 'não pertence à escola');
    }

    public function test_repeated_webhooks_create_exactly_one_transaction(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);

        $this->paid($charge, 200000, 'tx_1', 'evt_1')->assertOk()->assertJson(['status' => 'processed']);
        $this->paid($charge, 200000, 'tx_1', 'evt_1')->assertOk(); // same delivery again
        $this->paid($charge, 200000, 'tx_1', 'evt_1b')->assertOk(); // different event, same payment

        $this->assertSame(1, PaymentTransaction::count());
        $this->assertSame(200000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(2, ProviderWebhookEvent::count());
        $this->assertSame(PaymentCharge::STATUS_PAID, $charge->refresh()->status);
        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);
        $this->assertSame(99, PaymentTransaction::first()->fee_cents);
    }

    public function test_out_of_order_settled_before_confirmed_counts_once_and_never_downgrades(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);

        $this->paid($charge, 200000, 'tx_1', 'evt_settled', 'payment_settled')->assertOk();
        $this->paid($charge, 200000, 'tx_1', 'evt_confirmed')->assertOk();

        $tx = PaymentTransaction::sole();
        $this->assertSame(PaymentTransaction::STATUS_SETTLED, $tx->status);
        $this->assertNotNull($tx->settled_at);
        $this->assertSame(200000, (int) PaymentAllocation::sum('amount_cents'));
    }

    public function test_partial_payments_keep_accurate_balances_until_settled(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);

        $this->paid($charge, 50000, 'tx_1', 'evt_1');

        [$first, $second] = $debt->installments()->orderBy('installment_number')->get();
        $this->assertSame([50000, 'partial'], [$first->paid_cents, $first->status]);
        $this->assertSame([0, 'open'], [$second->paid_cents, $second->status]);
        $this->assertSame(PaymentCharge::STATUS_PARTIALLY_PAID, $charge->refresh()->status);
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->refresh()->status);

        $this->paid($charge, 150000, 'tx_2', 'evt_2');

        $this->assertSame(0, $debt->installments()->where('status', '!=', 'paid')->count());
        $this->assertSame(PaymentCharge::STATUS_PAID, $charge->refresh()->status);
        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);
    }

    public function test_one_payment_across_several_debts_is_allocated_in_order_and_never_overcounted(): void
    {
        $debtA = $this->debt();
        $debtB = $this->debt();
        $charge = $this->charge([
            ['debt' => $debtA, 'amount_cents' => 150000],
            ['debt' => $debtB, 'amount_cents' => 100000],
        ]);

        // Pays 300000 for a 250000 charge: each debt gets at most its item, 50000 stays unallocated.
        $this->paid($charge, 300000, 'tx_1', 'evt_1');

        $tx = PaymentTransaction::sole();
        $this->assertSame(150000, (int) PaymentAllocation::where('debt_id', $debtA->id)->sum('amount_cents'));
        $this->assertSame(100000, (int) PaymentAllocation::where('debt_id', $debtB->id)->sum('amount_cents'));
        $this->assertSame(50000, $tx->unallocated_cents);
        $this->assertSame($tx->amount_cents, (int) $tx->allocations()->sum('amount_cents') + $tx->unallocated_cents);

        // Different guardian cannot share a charge.
        $other = Guardian::create(['school_id' => $this->school->id, 'name' => 'Outro', 'document' => '98765432100', 'document_type' => 'cpf']);
        $debtC = $this->debt(['guardian_id' => $other->id]);
        $this->assertThrows(fn () => $this->charge([['debt' => $debtA, 'amount_cents' => 1000], ['debt' => $debtC, 'amount_cents' => 1000]]), DomainException::class);
    }

    public function test_refund_creates_compensating_allocations_and_reopens_settled_debt(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);
        $this->paid($charge, 200000, 'tx_1', 'evt_1');
        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);

        $refund = ['id' => 'evt_r1', 'type' => 'payment_refunded', 'charge_id' => $charge->provider_charge_id,
            'transaction_id' => 'rf_1', 'parent_transaction_id' => 'tx_1', 'amount_cents' => 30000];
        $this->webhook($refund)->assertOk();
        $this->webhook([...$refund, 'id' => 'evt_r1_dup'])->assertOk(); // same refund, another event

        $this->assertSame(1, PaymentTransaction::where('type', 'refund')->count());
        $this->assertSame(170000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(1, PaymentAllocation::where('amount_cents', '<', 0)->whereNotNull('reverses_allocation_id')->count());
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->refresh()->status);
        $this->assertSame([70000, 'partial'], [$debt->installments()->where('installment_number', 2)->value('paid_cents'), $debt->installments()->where('installment_number', 2)->value('status')]);
        $this->assertSame(PaymentCharge::STATUS_PARTIALLY_PAID, $charge->refresh()->status);

        // Refund larger than what is left is rejected and stored as failed.
        $this->webhook([...$refund, 'id' => 'evt_r2', 'transaction_id' => 'rf_2', 'amount_cents' => 999999])->assertOk()->assertJson(['status' => 'failed']);
        $this->assertSame(170000, (int) PaymentAllocation::sum('amount_cents'));
    }

    public function test_refund_arriving_before_its_payment_is_deferred_then_applied(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);

        $this->webhook(['id' => 'evt_r1', 'type' => 'payment_refunded', 'charge_id' => $charge->provider_charge_id,
            'transaction_id' => 'rf_1', 'parent_transaction_id' => 'tx_1', 'amount_cents' => 200000])
            ->assertOk()->assertJson(['status' => 'deferred']);

        $this->paid($charge, 200000, 'tx_1', 'evt_1');

        $this->assertSame('processed', ProviderWebhookEvent::where('idempotency_key', 'evt_r1')->value('processing_status'));
        $this->assertSame(0, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->refresh()->status);
        $this->assertSame(PaymentCharge::STATUS_CREATED, $charge->refresh()->status);
    }

    public function test_payments_on_a_signed_agreement_complete_it_without_touching_original_installments(): void
    {
        $contract = CommercialContract::create(['school_id' => $this->school->id, 'reference_code' => 'CT-1', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['approval_rules' => ['max_discount_bps' => '1000', 'max_installments' => '6']]);

        $debt = $this->debt();
        $agreements = app(AgreementService::class);
        $agreement = $agreements->propose($debt, ['kind' => Agreement::KIND_AGREEMENT, 'discount_cents' => 20000,
            'entry_amount_cents' => 60000, 'installments_count' => 2, 'first_due_date' => now()->addWeek()->toDateString()], $this->operator);
        $agreements->sign($agreement, ['acceptance_channel' => 'email', 'accepted_at' => now()->subHour(), 'acceptance_evidence_path' => 'a.pdf'], $this->operator);

        $entry = $agreement->installments()->where('installment_number', 0)->first();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 60000, 'agreement_installment' => $entry]]);
        $this->paid($charge, 60000, 'tx_1', 'evt_1');

        $this->assertSame('paid', $entry->refresh()->status);
        $this->assertSame(Debt::STATUS_AGREED, $debt->refresh()->status);

        $rest = $this->charge([['debt' => $debt, 'amount_cents' => 120000]]);
        $this->paid($rest, 120000, 'tx_2', 'evt_2');

        $this->assertSame(Agreement::STATUS_COMPLETED, $agreement->refresh()->status);
        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);
        $this->assertSame(0, (int) $debt->installments()->sum('paid_cents')); // originals untouched
    }

    public function test_external_payment_needs_finance_verification_before_counting(): void
    {
        $debt = $this->debt();
        $viewer = $this->user('school_viewer', $this->school);
        $collector = $this->user('collector');
        $finance = $this->user('finance');
        $service = app(PaymentReconciliationService::class);

        $report = $service->reportExternalPayment($debt, 100000, CarbonImmutable::yesterday(), $viewer, ['payment_method' => 'transferencia']);

        $this->assertSame(ExternalPaymentReport::STATUS_PENDING, $report->status);
        $this->assertSame(0, PaymentTransaction::count()); // a report is not money

        $this->assertThrows(fn () => $service->verifyExternalReport($report, 100000, $collector), DomainException::class);
        $this->assertThrows(fn () => $service->verifyExternalReport($report, 100000, $viewer), DomainException::class);

        $tx = $service->verifyExternalReport($report, 100000, $finance, 'Conferido no extrato.');

        $this->assertSame(PaymentTransaction::SOURCE_EXTERNAL, $tx->source);
        $this->assertSame(PaymentTransaction::STATUS_SETTLED, $tx->status);
        $this->assertSame('paid', $debt->installments()->where('installment_number', 1)->value('status'));
        $this->assertThrows(fn () => $service->verifyExternalReport($report, 100000, $finance), DomainException::class, 'já foi analisado');
    }

    public function test_debt_without_installments_is_paid_against_its_total_and_reopened_by_refund(): void
    {
        $debt = $this->debt();
        $debt->installments()->delete(); // imported with totals only (R$ 2.000,00)
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);

        $this->paid($charge, 120000, 'tx_1', 'evt_1');
        $this->assertSame(120000, $debt->refresh()->paidAgainstTotalCents());
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->status);

        // Second payment overshoots: only the 80000 still owed is applied, 20000 stays unallocated.
        $this->paid($charge, 100000, 'tx_2', 'evt_2');
        $this->assertSame(200000, $debt->refresh()->paidAgainstTotalCents());
        $this->assertSame(Debt::STATUS_SETTLED, $debt->status);
        $this->assertSame(20000, PaymentTransaction::where('provider_transaction_id', 'tx_2')->value('unallocated_cents'));
        $this->assertSame(0, PaymentAllocation::whereNotNull('debt_installment_id')->count());

        // Refund 50000 of tx_2: 20000 from its unallocated part, 30000 reversed from the debt total.
        $this->webhook(['id' => 'evt_r1', 'type' => 'payment_refunded', 'charge_id' => $charge->provider_charge_id,
            'transaction_id' => 'rf_1', 'parent_transaction_id' => 'tx_2', 'amount_cents' => 50000])->assertOk();

        $this->assertSame(170000, $debt->refresh()->paidAgainstTotalCents());
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->status);
    }

    public function test_external_payment_on_debt_without_installments_settles_it(): void
    {
        $debt = $this->debt();
        $debt->installments()->delete();

        $tx = app(PaymentReconciliationService::class)->verifyExternalReport(
            app(PaymentReconciliationService::class)->reportExternalPayment($debt, 200000, CarbonImmutable::yesterday(), $this->operator),
            200000,
            $this->user('finance'),
            'Conferido no extrato.',
        );

        $this->assertSame(0, $tx->unallocated_cents);
        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);
    }

    public function test_allocations_are_append_only(): void
    {
        $debt = $this->debt();
        $charge = $this->charge([['debt' => $debt, 'amount_cents' => 200000]]);
        $this->paid($charge, 200000, 'tx_1', 'evt_1');

        $allocation = PaymentAllocation::first();
        $this->assertThrows(fn () => $allocation->update(['amount_cents' => 1]), LogicException::class);
        $this->assertThrows(fn () => $allocation->delete(), LogicException::class);
    }
}
