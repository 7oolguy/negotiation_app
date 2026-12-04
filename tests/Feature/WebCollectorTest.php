<?php

namespace Tests\Feature;

use App\Livewire\App\Debts\Index as DebtsIndex;
use App\Livewire\App\Debts\Show as DebtShow;
use App\Livewire\App\Debts\Tabs\Agreements;
use App\Livewire\App\Painel;
use App\Models\Agreement;
use App\Models\CollectionAction;
use App\Models\CollectionTask;
use App\Models\CommercialContract;
use App\Models\Debt;
use App\Models\Guardian;
use App\Models\Payment;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\ContractVersioningService;
use App\Services\DebtLifecycleService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 3 of the web app: collector desk and debt case page. Fictional contract limits. */
class WebCollectorTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $collector;

    private User $otherCollector;

    private User $manager;

    private Debt $debt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-10 10:00'));
        Storage::fake('private');

        $this->school = School::factory()->create(['name' => 'Escola A']);
        $contract = CommercialContract::create(['school_id' => $this->school->id, 'reference_code' => 'CT-A', 'status' => 'active']);
        app(ContractVersioningService::class)->createVersion($contract, ['approval_rules' => ['max_discount_bps' => '1000', 'max_installments' => '6', 'min_entry_bps' => '2000']]);

        $this->collector = $this->user('collector', 'Cobradora Ana');
        $this->otherCollector = $this->user('collector', 'Cobrador Beto');
        $this->manager = $this->user('manager', 'Gestora Carla');
        $this->debt = $this->debt('Resp Silva');
        app(DebtLifecycleService::class)->assignCollector($this->debt, $this->collector, $this->manager);
    }

    private function user(string $role, string $name): User
    {
        return tap(User::factory()->create(['name' => $name]))->assignRole($role);
    }

    private function debt(string $guardian): Debt
    {
        $debt = Debt::create([
            'school_id' => $this->school->id,
            'student_id' => Student::create(['school_id' => $this->school->id, 'name' => "Aluno de {$guardian}", 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $this->school->id, 'name' => $guardian, 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'stage' => Debt::STAGE_COLLECTION,
        ]);
        $debt->installments()->create(['installment_number' => 1, 'due_date' => now()->subMonth(), 'principal_cents' => 100000]);

        return $debt;
    }

    public function test_painel_and_casos_show_a_collector_only_their_cases_and_tasks(): void
    {
        $other = $this->debt('Resp Souza');
        app(DebtLifecycleService::class)->assignCollector($other, $this->otherCollector, $this->manager);
        $lifecycle = app(DebtLifecycleService::class);
        $mine = $lifecycle->scheduleTask($this->debt, $this->collector, 'Ligar de novo', now()->subHour());
        $theirs = $lifecycle->scheduleTask($other, $this->otherCollector, 'Tarefa do Beto', now());

        $this->actingAs($this->collector);
        $this->get('/app')->assertOk()->assertSee('Ligar de novo')->assertDontSee('Tarefa do Beto');
        $this->get('/app/casos')->assertOk()->assertSee('Resp Silva')->assertDontSee('Resp Souza'); // default view: own portfolio
        $this->get('/app/mesa')->assertRedirect('/app/casos?visao=minha');

        Livewire::test(Painel::class)->call('completeTask', $theirs->id)->assertForbidden();
        Livewire::test(Painel::class)->call('completeTask', $mine->id);
        $this->assertSame(CollectionTask::STATUS_COMPLETED, $mine->refresh()->status);

        $this->actingAs($this->manager);
        Livewire::test(Painel::class)->assertSee('Tarefa do Beto')
            ->set('collectorId', (string) $this->otherCollector->id)->assertSee('Tarefa do Beto')->assertDontSee('Resp Silva');

        // Finance has no collection tasks of its own.
        $this->actingAs($this->user('finance', 'Fin'))->get('/app')->assertOk()->assertDontSee('Tarefa do Beto');
    }

    public function test_debt_list_finds_unassigned_cases(): void
    {
        $this->debt('Resp Livre');
        $this->actingAs($this->manager);

        Livewire::test(DebtsIndex::class)->set('view', 'sem-responsavel')->assertSee('Resp Livre')->assertDontSee('Resp Silva');
    }

    public function test_logging_a_contact_with_evidence_and_follow_up(): void
    {
        $this->actingAs($this->collector);
        $this->get("/app/casos/{$this->debt->id}")->assertOk()->assertSee('Resp Silva');

        Livewire::test(DebtShow::class, ['debt' => $this->debt])
            ->call('open', 'log')
            ->set('channel', CollectionAction::CHANNEL_PHONE)->set('outcome', 'promise_to_pay')
            ->set('notes', 'Prometeu pagar sexta')->set('isInternal', true)
            ->set('evidence', UploadedFile::fake()->create('ligacao.mp3', 20))
            ->set('followup', true)->set('followupTitle', 'Confirmar pagamento')->set('followupDueAt', '2026-10-16T10:00')
            ->call('logAction')->assertHasNoErrors()->assertSee('Ação registrada');

        $action = CollectionAction::where('notes', 'Prometeu pagar sexta')->sole();
        $this->assertTrue($action->is_internal);
        Storage::disk('private')->assertExists($action->evidence_path);
        $this->assertSame([(int) $this->collector->id, 'Confirmar pagamento'], [(int) CollectionTask::sole()->assigned_to, CollectionTask::sole()->title]);
    }

    public function test_stage_suspension_close_and_responsible_follow_the_service_rules(): void
    {
        $this->actingAs($this->collector);
        $page = Livewire::test(DebtShow::class, ['debt' => $this->debt]);

        // Forward needs a reason; then the case moves one stage and never back.
        $page->call('open', 'advance')->call('advance')->assertSee('Informe por que');
        $page->set('reason', 'Sem resposta após 5 contatos')->call('advance')->assertSee('Caso encaminhado para Serasa');
        $this->assertSame(Debt::STAGE_SERASA, $this->debt->refresh()->stage);

        $page->call('open', 'suspend')->set('suspensionReason', 'disputed')->set('reason', 'Responsável contesta')->call('suspend')->assertSee('Cobrança suspensa.');
        $this->assertSame([Debt::SITUATION_SUSPENDED, 'disputed'], [$this->debt->refresh()->situation, $this->debt->suspension_reason]);
        $page->assertSee('Retomar cobrança'); // the next step while suspended

        // A suspended case cannot be negotiated: the service blocks it and the tab says why.
        Livewire::test(Agreements::class, ['debt' => $this->debt])
            ->set('kind', Agreement::KIND_PROMISE)->set('firstDueDate', '2026-10-20')->call('propose')
            ->assertSee('Cobrança suspensa');
        $this->assertSame(0, Agreement::count());

        $page->call('open', 'resume')->set('reason', 'Escola confirmou o débito')->call('resume')->assertSee('Cobrança retomada.');
        $this->assertTrue($this->debt->refresh()->isOpen());

        // Only managers write a case off.
        Livewire::test(DebtShow::class, ['debt' => $this->debt])->set('reason', 'x')->call('close')->assertForbidden();

        // Collectors cannot reassign; managers can.
        $page->set('collectorId', (string) $this->otherCollector->id)->call('assign')->assertForbidden();
        $this->actingAs($this->manager);
        Livewire::test(DebtShow::class, ['debt' => $this->debt])->set('collectorId', (string) $this->otherCollector->id)->call('assign')->assertHasNoErrors();
        $this->assertSame((int) $this->otherCollector->id, (int) $this->debt->refresh()->activeAssignment->collector_id);
        Livewire::test(DebtShow::class, ['debt' => $this->debt])->call('open', 'close')->set('reason', 'Escola retirou a dívida')->call('close')->assertSee('Caso encerrado.');
        $this->assertSame(Debt::SITUATION_CLOSED, $this->debt->refresh()->situation);
    }

    public function test_agreement_outside_limits_needs_another_managers_approval_and_signature_evidence(): void
    {
        $this->actingAs($this->manager);
        Livewire::test(Agreements::class, ['debt' => $this->debt])
            ->set('kind', Agreement::KIND_AGREEMENT)->set('discount', '300,00')->set('entry', '200,00')->set('installments', '3')->set('firstDueDate', '2026-10-20')
            ->call('propose')->assertHasNoErrors();
        $agreement = Agreement::sole();
        $this->assertSame(Agreement::STATUS_PENDING_APPROVAL, $agreement->status); // 30% discount > 10% limit

        // The proposer cannot approve their own proposal.
        Livewire::test(Agreements::class, ['debt' => $this->debt])->call('show', "approve:{$agreement->id}")->call('decide', $agreement->id)->assertSee('segregação');

        $this->actingAs($this->user('manager', 'Gestor Dois'));
        Livewire::test(Agreements::class, ['debt' => $this->debt])->call('show', "approve:{$agreement->id}")->call('decide', $agreement->id)->assertSee('Acordo aprovado');

        $this->actingAs($this->collector);
        $tab = Livewire::test(Agreements::class, ['debt' => $this->debt])->call('show', "sign:{$agreement->id}")
            ->set('acceptanceChannel', array_key_first(Agreement::ACCEPTANCE_CHANNELS))->call('sign', $agreement->id)->assertHasErrors('acceptanceEvidence');
        $tab->set('acceptanceEvidence', UploadedFile::fake()->create('aceite.pdf', 10, 'application/pdf'))->call('sign', $agreement->id)->assertHasNoErrors();

        $this->assertSame(Agreement::STATUS_SIGNED, $agreement->refresh()->status);
        $this->assertSame(['agreed', Debt::SITUATION_OPEN], [$this->debt->refresh()->negotiationState(), $this->debt->situation], 'signed is not settled');

        // Ids from another debt are rejected.
        $foreign = $this->debt('Resp Outro');
        Livewire::test(Agreements::class, ['debt' => $foreign])->call('show', "cancel:{$agreement->id}")->set('reason', 'x')->call('close', $agreement->id)->assertNotFound();
    }

    public function test_case_page_is_closed_to_schools_and_other_schools_ids(): void
    {
        $viewer = $this->user('school_viewer', 'Escola');
        $viewer->schools()->attach($this->school);
        $this->actingAs($viewer)->get("/app/casos/{$this->debt->id}")->assertRedirect('/portal');

        $this->actingAs($this->collector)->get('/app/casos/999999')->assertNotFound();
    }

    public function test_staff_records_a_payment_for_finance_to_check(): void
    {
        $this->actingAs($this->collector);
        Livewire::test(DebtShow::class, ['debt' => $this->debt])
            ->call('open', 'report')
            ->set('reportAmount', '12,345')->call('reportPayment')->assertHasErrors('reportAmount')
            ->set('reportAmount', '250,00')->set('reportPaidOn', '2026-10-11')->call('reportPayment')->assertHasErrors('reportPaidOn') // future
            ->set('reportPaidOn', '2026-10-09')->set('reportMethod', 'dinheiro')->set('reportReceivedBy', Payment::RECEIVED_BY_OFFICE)
            ->set('reportEvidence', UploadedFile::fake()->create('recibo.pdf', 20, 'application/pdf'))
            ->call('reportPayment')->assertHasNoErrors()->assertSee('Aguardando conferência');

        $payment = Payment::sole();
        $this->assertSame([25000, Payment::STATUS_REPORTED, 'dinheiro', Payment::RECEIVED_BY_OFFICE, (int) $this->collector->id],
            [$payment->amount_cents, $payment->status, $payment->method, $payment->received_by, (int) $payment->reported_by]);
        Storage::disk('private')->assertExists($payment->evidence_path);
        $this->assertSame(0, (int) $this->debt->paymentAllocations()->sum('amount_cents'), 'a record is not money until finance confirms it');

        Livewire::test(DebtShow::class, ['debt' => $this->debt])->set('tab', 'pagamentos')->assertSee('Aguardando conferência')->assertSee('Escritório');
    }

    /** Regression (was DebtInfolistAmountsTest on the old Filament page): amounts show in BRL, with their breakdown. */
    public function test_case_page_shows_the_amount_breakdown_in_brl(): void
    {
        $this->debt->update(['principal_cents' => 150000, 'interest_cents' => 5000, 'fine_cents' => 3000, 'correction_cents' => 2000]);

        $this->actingAs($this->collector)->get("/app/casos/{$this->debt->id}")->assertOk()
            ->assertSee('R$ 1.600,00')->assertSee('Principal R$ 1.500,00')->assertSee('juros R$ 50,00')
            ->assertSee('multa R$ 30,00')->assertSee('correção R$ 20,00');
    }
}
