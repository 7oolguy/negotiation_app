<?php

namespace Tests\Feature;

use App\Models\AttributionDecision;
use App\Models\CollectionAction;
use App\Models\CommercialContract;
use App\Models\CommissionInvoice;
use App\Models\CommissionInvoiceLine;
use App\Models\Debt;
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
use App\Services\AttributionService;
use App\Services\ChargeService;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use App\Services\MonthlyClosingService;
use App\Services\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Race conditions on money paths (Phase 11).
 *
 * SQLite has no row locks, so two real processes cannot be raced here.
 * Instead each test runs the "winner" at the exact moment the "loser" has
 * read the state and is about to write (hooked on the loser's read query).
 * That reproduces what lockForUpdate cannot prevent on production databases
 * (rows that do not exist yet) and proves the unique-key backstops recover
 * to the same end state as a single run.
 */
class Phase11ConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $finance;

    private PaymentReconciliationService $reconciliation;

    /** Armed race: [predicate, winner] fired once on the first matching query. */
    private ?array $race = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['payments.providers.fake.webhook_secret' => 'test-secret']);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $this->school = School::factory()->create();
        $this->finance = $this->user('finance');
        $this->reconciliation = app(PaymentReconciliationService::class);

        DB::listen(function (QueryExecuted $query): void {
            if ($this->race === null || ! ($this->race[0])($query)) {
                return;
            }
            $winner = $this->race[1];
            $this->race = null; // disarm before the winner runs its own queries
            $winner();
        });
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => $role]));

        return $user;
    }

    /** Fire $winner right after the first query that reads $table with $binding. */
    private function raceOn(string $table, string $binding, callable $winner): void
    {
        $this->race = [
            fn (QueryExecuted $q): bool => str_starts_with(strtolower($q->sql), 'select')
                && str_contains($q->sql, "\"{$table}\"")
                && in_array($binding, $q->bindings), // loose: ids bind as int
            $winner,
        ];
    }

    private function debt(int $cents = 100000): Debt
    {
        $debt = Debt::create([
            'school_id' => $this->school->id,
            'student_id' => Student::create(['school_id' => $this->school->id, 'name' => 'Aluno', 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $this->school->id, 'name' => 'Resp', 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => $cents,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
        $debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => $cents]);

        return $debt;
    }

    private function charge(Debt $debt, int $cents): PaymentCharge
    {
        $account = SchoolPaymentAccount::firstOrCreate(['provider' => 'fake', 'provider_account_ref' => 'acc'], [
            'school_id' => $this->school->id, 'beneficiary_name' => 'Escola', 'beneficiary_document' => '00000000000191',
            'verification_status' => SchoolPaymentAccount::STATUS_VERIFIED,
        ]);

        return app(ChargeService::class)->issue($account, [['debt' => $debt, 'amount_cents' => $cents]], 'pix', CarbonImmutable::today()->addDay(), $this->user('manager'));
    }

    /** Store a verified provider event without processing it (as ingest does before process()). */
    private function storedEvent(array $data): ProviderWebhookEvent
    {
        return ProviderWebhookEvent::create([
            'provider' => 'fake',
            'idempotency_key' => $data['id'],
            'event_type' => $data['type'],
            'provider_charge_id' => $data['charge_id'] ?? null,
            'provider_transaction_id' => $data['transaction_id'] ?? null,
            'payload' => $data,
        ]);
    }

    public function test_confirmed_and_settled_events_racing_for_one_payment_count_it_once_and_both_succeed(): void
    {
        $debt = $this->debt();
        $charge = $this->charge($debt, 100000);
        $base = ['charge_id' => $charge->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 100000];
        $confirmed = $this->storedEvent(['id' => 'evt_confirmed', 'type' => 'payment_confirmed'] + $base);
        $settled = $this->storedEvent(['id' => 'evt_settled', 'type' => 'payment_settled'] + $base);

        // "settled" reads "no transaction yet"; "confirmed" then records it first.
        $this->raceOn('payment_transactions', 'tx_1', fn () => $this->reconciliation->process($confirmed));
        $this->reconciliation->process($settled);

        $this->assertNull($this->race, 'race was not triggered');
        $this->assertSame(ProviderWebhookEvent::STATUS_PROCESSED, $confirmed->refresh()->processing_status);
        $this->assertSame(ProviderWebhookEvent::STATUS_PROCESSED, $settled->refresh()->processing_status, (string) $settled->processing_error);

        $tx = PaymentTransaction::sole();
        $this->assertSame(PaymentTransaction::STATUS_SETTLED, $tx->status); // the loser's settlement was not lost
        $this->assertSame(100000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(1, AttributionDecision::count());
        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);
    }

    public function test_two_events_for_the_same_refund_reverse_it_once(): void
    {
        $debt = $this->debt();
        $charge = $this->charge($debt, 100000);
        $this->reconciliation->process($this->storedEvent(['id' => 'evt_pay', 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 100000]));

        $refund = ['type' => 'payment_refunded', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => 'rf_1', 'parent_transaction_id' => 'tx_1', 'amount_cents' => 30000];
        $first = $this->storedEvent(['id' => 'evt_rf_a'] + $refund);
        $second = $this->storedEvent(['id' => 'evt_rf_b'] + $refund);

        $this->raceOn('payment_transactions', 'rf_1', fn () => $this->reconciliation->process($first));
        $this->reconciliation->process($second);

        $this->assertNull($this->race, 'race was not triggered');
        $this->assertSame(ProviderWebhookEvent::STATUS_PROCESSED, $second->refresh()->processing_status, (string) $second->processing_error);
        $this->assertSame(1, PaymentTransaction::where('type', PaymentTransaction::TYPE_REFUND)->count());
        $this->assertSame(70000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(70000, (int) $debt->installments()->sole()->paid_cents);
    }

    public function test_duplicate_webhook_delivery_racing_on_ingest_is_stored_once(): void
    {
        $debt = $this->debt();
        $charge = $this->charge($debt, 100000);
        $body = json_encode(['id' => 'evt_1', 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 100000]);
        $headers = ['x-fake-signature' => FakePaymentProvider::sign($body)];

        // Both deliveries see "not stored yet"; the second one inserts first.
        $this->raceOn('provider_webhook_events', 'evt_1', fn () => $this->reconciliation->ingest('fake', $body, $headers));
        $this->reconciliation->ingest('fake', $body, $headers);

        $this->assertNull($this->race, 'race was not triggered');
        $this->assertSame(1, ProviderWebhookEvent::count());
        $this->assertSame(1, PaymentTransaction::count());
        $this->assertSame(100000, (int) PaymentAllocation::sum('amount_cents'));
    }

    public function test_overlapping_charges_for_the_same_debt_never_over_allocate(): void
    {
        $debt = $this->debt();
        $first = $this->charge($debt, 100000);
        $second = $this->charge($debt, 100000);

        foreach ([[$first, 'tx_1'], [$second, 'tx_2']] as [$charge, $tx]) {
            $this->reconciliation->process($this->storedEvent(['id' => "evt_{$tx}", 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => $tx, 'amount_cents' => 100000]));
        }

        // The debt absorbs exactly its balance; the surplus waits for a finance decision.
        $this->assertSame(100000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(100000, (int) PaymentTransaction::sum('unallocated_cents'));
        $this->assertSame(100000, (int) $debt->installments()->sole()->paid_cents);
    }

    public function test_concurrent_month_closings_return_the_same_invoice(): void
    {
        $contract = CommercialContract::create(['school_id' => $this->school->id, 'reference_code' => 'CT-1', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['rate_type' => 'percentage', 'rate_bps' => 1000]); // fictional rate

        $debt = $this->debt();
        $action = app(DebtLifecycleService::class)->logAction($debt, ['channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => 'promise_to_pay', 'acted_at' => now()->subDay()], $this->user('collector'));
        $charge = $this->charge($debt, 100000);
        $this->reconciliation->process($this->storedEvent(['id' => 'evt_1', 'type' => 'payment_confirmed', 'charge_id' => $charge->provider_charge_id, 'transaction_id' => 'tx_1', 'amount_cents' => 100000]));
        app(AttributionService::class)->decide(AttributionDecision::sole(), true, $this->finance, 'Contato documentado.', [$action->id]);

        $this->travelTo(CarbonImmutable::parse('2026-11-05'));
        $closing = app(MonthlyClosingService::class);
        $october = CarbonImmutable::parse('2026-10-01');

        // The loser checked "no invoice yet"; the winner closes the month before it locks the entries.
        $winnerInvoice = null;
        $this->raceOn('commission_invoices', (string) $this->school->id, function () use ($closing, $october, &$winnerInvoice): void {
            $winnerInvoice = $closing->close($this->school, $october, $this->finance);
        });
        $loserInvoice = $closing->close($this->school, $october, $this->finance);

        $this->assertNull($this->race, 'race was not triggered');
        $this->assertNotNull($winnerInvoice);
        $this->assertTrue($winnerInvoice->is($loserInvoice));
        $this->assertSame(1, CommissionInvoice::count());
        $this->assertSame(1, CommissionInvoiceLine::count());
    }
}
