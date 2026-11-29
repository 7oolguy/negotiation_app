<?php

namespace Tests\Feature;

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
use App\Services\ChargeService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RetryWebhooksTest extends TestCase
{
    use RefreshDatabase;

    private PaymentCharge $charge;

    private Debt $debt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $school = School::factory()->create();
        $this->debt = Debt::create([
            'school_id' => $school->id,
            'student_id' => Student::create(['school_id' => $school->id, 'name' => 'Aluno', 'enrollment_code' => 'RA-1', 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $school->id, 'name' => 'Resp', 'document' => '12345678901', 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
        $this->debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        $account = SchoolPaymentAccount::create([
            'school_id' => $school->id, 'provider' => 'fake', 'provider_account_ref' => 'acc', 'beneficiary_name' => 'Escola',
            'beneficiary_document' => '00000000000191', 'verification_status' => SchoolPaymentAccount::STATUS_VERIFIED,
        ]);
        $manager = User::factory()->create();
        $manager->assignRole(Role::firstOrCreate(['name' => 'manager']));
        $this->charge = app(ChargeService::class)->issue($account, [['debt' => $this->debt, 'amount_cents' => 100000]], 'pix', CarbonImmutable::today()->addDay(), $manager);
    }

    /** A stored event as left behind by an earlier, unfinished run. */
    private function event(string $id, string $status, int $attempts = 0, array $data = []): ProviderWebhookEvent
    {
        $payload = ['id' => $id, 'type' => 'payment_confirmed', 'charge_id' => $this->charge->provider_charge_id, 'transaction_id' => "tx_{$id}", 'amount_cents' => 100000, ...$data];

        return ProviderWebhookEvent::create([
            'provider' => 'fake', 'idempotency_key' => $id, 'event_type' => $payload['type'],
            'provider_charge_id' => $payload['charge_id'], 'provider_transaction_id' => $payload['transaction_id'],
            'payload' => $payload, 'processing_status' => $status, 'attempts' => $attempts,
        ]);
    }

    public function test_failed_event_is_recovered_once_its_backoff_has_passed(): void
    {
        $event = $this->event('evt_1', ProviderWebhookEvent::STATUS_FAILED, attempts: 3); // backoff 2^3 = 8 min

        $this->travel(5)->minutes();
        $this->artisan('bomtrato:retry-webhooks')->expectsOutputToContain('Reprocessados: 0')->assertSuccessful();
        $this->assertSame(ProviderWebhookEvent::STATUS_FAILED, $event->refresh()->processing_status);

        $this->travel(5)->minutes();
        $this->artisan('bomtrato:retry-webhooks')->expectsOutputToContain('processed: 1')->assertSuccessful();

        $this->assertSame(ProviderWebhookEvent::STATUS_PROCESSED, $event->refresh()->processing_status);
        $this->assertSame(4, $event->attempts);
        $this->assertSame(100000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(Debt::STATUS_SETTLED, $this->debt->refresh()->status);

        // Running again changes nothing: the money is counted once.
        $this->travel(2)->hours();
        $this->artisan('bomtrato:retry-webhooks')->expectsOutputToContain('Reprocessados: 0')->assertSuccessful();
        $this->assertSame(1, PaymentTransaction::count());
    }

    public function test_only_abandoned_pending_events_are_picked_up(): void
    {
        $abandoned = $this->event('evt_old', ProviderWebhookEvent::STATUS_PENDING);
        $this->travel(15)->minutes();
        $inFlight = $this->event('evt_new', ProviderWebhookEvent::STATUS_PENDING);

        $this->artisan('bomtrato:retry-webhooks')->assertSuccessful();

        $this->assertSame(ProviderWebhookEvent::STATUS_PROCESSED, $abandoned->refresh()->processing_status);
        $this->assertSame(ProviderWebhookEvent::STATUS_PENDING, $inFlight->refresh()->processing_status);
    }

    public function test_processed_and_unmatched_events_are_never_touched(): void
    {
        $processed = $this->event('evt_p', ProviderWebhookEvent::STATUS_PROCESSED, attempts: 1);
        $unmatched = $this->event('evt_u', ProviderWebhookEvent::STATUS_UNMATCHED, attempts: 1);
        $this->travel(2)->hours();

        $this->artisan('bomtrato:retry-webhooks')->expectsOutputToContain('Reprocessados: 0')->assertSuccessful();

        $this->assertSame(1, $processed->refresh()->attempts);
        $this->assertSame(1, $unmatched->refresh()->attempts);
        $this->assertSame(0, PaymentTransaction::count());
    }

    public function test_deferred_refund_is_applied_once_its_payment_exists(): void
    {
        $refund = $this->event('evt_rf', ProviderWebhookEvent::STATUS_DEFERRED, attempts: 1, data: [
            'type' => 'payment_refunded', 'transaction_id' => 'rf_1', 'parent_transaction_id' => 'tx_evt_pay', 'amount_cents' => 40000,
        ]);
        $this->travel(5)->minutes();
        $this->event('evt_pay', ProviderWebhookEvent::STATUS_FAILED, attempts: 1);
        $this->travel(5)->minutes();

        // Oldest first would retry the refund before its payment; the payment lands, and the next run applies the refund.
        $this->artisan('bomtrato:retry-webhooks')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('bomtrato:retry-webhooks')->assertSuccessful();

        $this->assertSame(ProviderWebhookEvent::STATUS_PROCESSED, $refund->refresh()->processing_status);
        $this->assertSame(60000, (int) PaymentAllocation::sum('amount_cents'));
    }

    public function test_gives_up_at_the_attempt_limit_and_raises_a_critical_log(): void
    {
        Log::spy();
        // A payment event without amount fails on every attempt.
        $broken = $this->event('evt_bad', ProviderWebhookEvent::STATUS_FAILED, attempts: 2, data: ['amount_cents' => 0]);
        $this->travel(5)->minutes();

        $this->artisan('bomtrato:retry-webhooks', ['--max-attempts' => 3])->assertSuccessful();

        $this->assertSame([ProviderWebhookEvent::STATUS_FAILED, 3], [$broken->refresh()->processing_status, $broken->attempts]);
        Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context): bool => $context['event_id'] === $broken->id);

        // Past the limit it is left alone for a human.
        $this->travel(2)->hours();
        $this->artisan('bomtrato:retry-webhooks', ['--max-attempts' => 3])->expectsOutputToContain('Reprocessados: 0')->assertSuccessful();
        $this->assertSame(3, $broken->refresh()->attempts);
    }
}
