<?php

namespace Tests\Feature;

use App\Livewire\App\Payments;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\PaymentService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** The finance payments queue at /app/pagamentos: confirm, reject, refund. */
class WebPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $finance;

    private Debt $debt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));
        Storage::fake('private');

        $this->school = School::factory()->create(['name' => 'Escola Alfa']);
        $this->finance = $this->user('finance', 'Fin Ana');
        $this->debt = $this->debt('Aluno Beta');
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

    private function record(Debt $debt, int $cents = 100000, array $extra = []): Payment
    {
        return app(PaymentService::class)->record($debt, $cents, CarbonImmutable::yesterday(), Payment::RECEIVED_BY_SCHOOL, $this->user('collector', 'Cob '.uniqid()), $extra);
    }

    public function test_only_finance_roles_reach_the_payments_queue(): void
    {
        foreach ([$this->user('collector', 'Cob'), $this->user('legal', 'Adv')] as $user) {
            $this->actingAs($user);
            $this->get('/app/pagamentos')->assertForbidden();
            Livewire::test(Payments::class)->assertForbidden();
            $this->get('/app')->assertDontSee(route('app.payments'));
        }

        // School users never enter the staff area (sent to their portal).
        $this->actingAs($this->user('school_viewer', 'Esc', $this->school));
        $this->get('/app/pagamentos')->assertRedirect('/portal');

        foreach ([$this->finance, $this->user('manager', 'Ger')] as $user) {
            $this->actingAs($user);
            $this->get('/app/pagamentos')->assertOk();
            $this->get('/app')->assertSee('Financeiro')->assertSee(route('app.payments'));
        }
    }

    public function test_finance_confirms_rejects_and_refunds(): void
    {
        Storage::disk('private')->put('payment-evidence/receipt.pdf', 'pdf');
        $payment = $this->record($this->debt, 100000, ['evidence_path' => 'payment-evidence/receipt.pdf', 'method' => 'pix']);
        $other = $this->record($this->debt('Aluno Gama'), 30000);
        $this->actingAs($this->finance);

        $page = Livewire::test(Payments::class)
            ->assertSee(route('payments.evidence', $payment))
            ->call('show', "confirm:{$payment->id}")
            ->assertSet('amount', '1.000,00')
            ->set('amount', '0')->set('notes', 'Extrato.')->call('confirm', $payment->id)->assertHasErrors('amount')
            ->set('amount', '1.000,00')->call('confirm', $payment->id)
            ->assertSee('Pagamento confirmado.');

        $this->assertSame(Payment::STATUS_CONFIRMED, $payment->refresh()->status);
        $this->assertSame(Debt::STATUS_SETTLED, $this->debt->refresh()->status);
        $this->get(route('payments.evidence', $payment))->assertOk();

        // Already checked (stale page): service message, nothing changes.
        $page->set('amount', '10,00')->set('notes', 'x')->call('confirm', $payment->id)->assertSee('Este pagamento já foi conferido.');

        $page->call('show', "reject:{$other->id}")->call('reject', $other->id)->assertHasErrors('notes')
            ->set('notes', 'Crédito não encontrado no extrato.')->call('reject', $other->id)->assertSee('Pagamento recusado.');
        $this->assertSame(Payment::STATUS_REJECTED, $other->refresh()->status);

        $page->set('status', Payment::STATUS_CONFIRMED)->call('show', "refund:{$payment->id}")
            ->set('notes', 'Pix devolvido pelo banco.')->call('refund', $payment->id)->assertSee('Pagamento estornado.');
        $this->assertSame(Payment::STATUS_REFUNDED, $payment->refresh()->status);
        $this->assertSame(Debt::STATUS_ACTIVE_COLLECTION, $this->debt->refresh()->status);

        Livewire::test(Payments::class)->set('notes', 'x')->call('reject', 999999)->assertNotFound();
    }
}
