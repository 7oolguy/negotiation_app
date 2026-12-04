<?php

namespace Tests\Feature;

use App\Models\Debt;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Payments as the flowchart describes them: recorded, checked by finance,
 * then confirmed (money counts) or rejected; refunds are authorized and
 * reverse everything the payment did.
 */
class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $finance;

    private PaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));

        $this->school = School::factory()->create();
        $this->finance = $this->user('finance');
        $this->payments = app(PaymentService::class);
    }

    private function user(string $role, ?School $school = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::firstOrCreate(['name' => $role]));
        $school && $user->schools()->attach($school);

        return $user;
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

    private function record(Debt $debt, int $cents, string $receivedBy = Payment::RECEIVED_BY_OFFICE): Payment
    {
        return $this->payments->record($debt, $cents, CarbonImmutable::today(), $receivedBy, $this->user('collector'));
    }

    public function test_a_recorded_payment_is_not_money_until_finance_confirms_it(): void
    {
        $debt = $this->debt();
        $payment = $this->record($debt, 40000);

        $this->assertSame(Payment::STATUS_REPORTED, $payment->status);
        $this->assertSame(0, PaymentAllocation::count());
        $this->assertSame(100000, $debt->remainingCents());

        $this->payments->confirm($payment, 40000, $this->finance, 'Conferido no extrato.');

        $this->assertSame(Payment::STATUS_CONFIRMED, $payment->refresh()->status);
        $this->assertSame(60000, $debt->remainingCents());
    }

    public function test_full_payment_settles_the_debt_and_refund_reopens_it(): void
    {
        $debt = $this->debt();
        $payment = $this->payments->confirm($this->record($debt, 100000), 100000, $this->finance, 'Conferido.');

        $this->assertSame(Debt::STATUS_SETTLED, $debt->refresh()->status);

        $this->payments->refund($payment, $this->finance, 'Cheque devolvido.');

        $this->assertSame(Payment::STATUS_REFUNDED, $payment->refresh()->status);
        $this->assertSame(0, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $debt->refresh()->status);
        $this->assertSame(100000, $debt->remainingCents());
    }

    public function test_finance_confirms_the_checked_amount_and_surplus_stays_unallocated(): void
    {
        $debt = $this->debt();
        $this->payments->confirm($this->record($debt, 80000), 80000, $this->finance, 'Conferido.');
        $second = $this->payments->confirm($this->record($debt, 50000), 45000, $this->finance, 'Extrato mostra 450,00.');

        // The debt absorbs exactly its balance; the surplus is visible on the payment.
        $this->assertSame(45000, $second->amount_cents);
        $this->assertSame(25000, $second->unallocated_cents);
        $this->assertSame(100000, (int) PaymentAllocation::sum('amount_cents'));
    }

    public function test_only_finance_decides_and_only_once(): void
    {
        $payment = $this->record($this->debt(), 10000);

        foreach (['collector', 'legal'] as $role) {
            $this->assertRefused(fn () => $this->payments->confirm($payment, 10000, $this->user($role), 'x'));
        }
        $this->assertRefused(fn () => $this->payments->refund($payment, $this->finance, 'Ainda não confirmado.'));

        $this->payments->reject($payment, $this->finance, 'Sem crédito no extrato.');

        $this->assertRefused(fn () => $this->payments->confirm($payment, 10000, $this->finance, 'x'));
        $this->assertSame(Payment::STATUS_REJECTED, $payment->refresh()->status);
        $this->assertSame(0, PaymentAllocation::count());
    }

    public function test_recording_rules(): void
    {
        $debt = $this->debt();
        $schoolUser = $this->user('school_viewer', $this->school);

        $this->assertRefused(fn () => $this->payments->record($debt, 0, CarbonImmutable::today(), Payment::RECEIVED_BY_SCHOOL, $schoolUser));
        $this->assertRefused(fn () => $this->payments->record($debt, 100, CarbonImmutable::tomorrow(), Payment::RECEIVED_BY_SCHOOL, $schoolUser));
        // A school only reports money it received itself.
        $this->assertRefused(fn () => $this->payments->record($debt, 100, CarbonImmutable::today(), Payment::RECEIVED_BY_OFFICE, $schoolUser));
        // Another school's user cannot touch this debt.
        $this->assertRefused(fn () => $this->payments->record($debt, 100, CarbonImmutable::today(), Payment::RECEIVED_BY_SCHOOL, $this->user('school_viewer', School::factory()->create())));

        $this->assertSame(Payment::STATUS_REPORTED, $this->payments->record($debt, 100, CarbonImmutable::today(), Payment::RECEIVED_BY_SCHOOL, $schoolUser)->status);
    }

    public function test_two_reviewers_confirming_at_once_count_the_payment_once(): void
    {
        $debt = $this->debt();
        $payment = $this->record($debt, 30000);
        $other = $this->user('manager');
        $winnerRefused = false;

        // Right after the first reviewer claims the payment, a second one tries the same.
        $armed = true;
        DB::listen(function (QueryExecuted $q) use (&$armed, &$winnerRefused, $payment, $other): void {
            if (! $armed || ! str_starts_with(strtolower($q->sql), 'update "payments"')) {
                return;
            }
            $armed = false;
            try {
                $this->payments->confirm($payment, 30000, $other, 'Também conferi.');
            } catch (DomainException) {
                $winnerRefused = true;
            }
        });

        $this->payments->confirm($payment, 30000, $this->finance, 'Conferido.');

        $this->assertTrue($winnerRefused);
        $this->assertSame(30000, (int) PaymentAllocation::sum('amount_cents'));
        $this->assertSame(70000, $debt->remainingCents());
    }

    private function assertRefused(callable $call): void
    {
        try {
            $call();
        } catch (DomainException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the service to refuse.');
    }
}
