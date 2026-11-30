<?php

namespace Tests\Feature;

use App\Livewire\App\Debts\Tabs\Judicial;
use App\Livewire\App\Debts\Tabs\Notices;
use App\Livewire\App\Debts\Tabs\Serasa;
use App\Livewire\App\Legal\Cases\Show as CaseShow;
use App\Livewire\App\Legal\Desk;
use App\Models\Debt;
use App\Models\ExtrajudicialNotice;
use App\Models\Guardian;
use App\Models\JudicialCase;
use App\Models\JudicialCaseEvent;
use App\Models\School;
use App\Models\SerasaRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** Phase 4 of the web app: legal tabs on the case page, judicial case page and Mesa do Jurídico. */
class WebLegalTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $lawyer;

    private User $manager;

    private User $otherManager;

    private Debt $debt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00'));
        Storage::fake('private');

        $this->school = School::factory()->create(['name' => 'Escola A']);
        $this->lawyer = $this->user('legal', 'Advogada Lia');
        $this->manager = $this->user('manager', 'Gestora Carla');
        $this->otherManager = $this->user('manager', 'Gestor Davi');
        $this->debt = $this->debt('Resp Silva');
    }

    private function user(string $role, string $name, ?School $school = null): User
    {
        $user = tap(User::factory()->create(['name' => $name]))->assignRole($role);
        $school && $user->schools()->attach($school);

        return $user;
    }

    private function debt(string $guardian): Debt
    {
        return Debt::create([
            'school_id' => $this->school->id,
            'student_id' => Student::create(['school_id' => $this->school->id, 'name' => "Aluno de {$guardian}", 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $this->school->id, 'name' => $guardian, 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
        ]);
    }

    private function legal(): LegalEscalationService
    {
        return app(LegalEscalationService::class);
    }

    private function filedCase(Debt $debt): JudicialCase
    {
        $case = $this->legal()->openJudicialReview($debt, 'Fundamentos.', $this->lawyer);
        $this->legal()->decideJudicialReview($case, true, 'Ajuizar.', $this->manager);

        return $this->legal()->registerFiling($case->fresh(), ['lawyer_name' => 'Dra. Lia', 'court' => '1ª Vara Cível', 'case_number' => '0001234-56.2026', 'filed_on' => '2026-10-19'], $this->lawyer);
    }

    public function test_only_the_legal_team_reaches_the_legal_screens(): void
    {
        $case = $this->legal()->openJudicialReview($this->debt, 'Fundamentos.', $this->lawyer);

        foreach ([$this->user('collector', 'Cob'), $this->user('finance', 'Fin')] as $outsider) {
            $this->actingAs($outsider);
            $this->get('/app/juridico')->assertForbidden();
            $this->get('/app/juridico/casos')->assertForbidden();
            $this->get("/app/juridico/casos/{$case->id}")->assertForbidden();
            $this->get("/app/dividas/{$this->debt->id}?aba=serasa")->assertOk()->assertDontSee('Notificações')->assertDontSee('Solicitar negativação');
            $this->get('/app')->assertDontSee('Mesa do Jurídico');
            Livewire::test(Serasa::class, ['debt' => $this->debt])->assertForbidden();
        }

        $this->actingAs($this->user('school_viewer', 'Escola', $this->school))->get('/app/juridico')->assertRedirect('/portal');

        $this->actingAs($this->lawyer);
        $this->get('/app')->assertSee('Mesa do Jurídico')->assertSee(route('app.legal.desk'));
        $this->get('/app/juridico')->assertOk()->assertSee('Prazos a vencer');
        $this->get('/app/juridico/casos')->assertOk()->assertSee('Resp Silva');
        $this->get("/app/juridico/casos/{$case->id}")->assertOk()->assertSee('Fundamentos.');
        $this->get("/app/dividas/{$this->debt->id}?aba=serasa")->assertOk()->assertSee('Notificações')->assertSee('Solicitar negativação')->assertDontSee('Jurídico (painel atual)');
    }

    public function test_serasa_tab_flow_with_private_evidence_and_separation_of_duties(): void
    {
        $this->actingAs($this->lawyer);
        $tab = Livewire::test(Serasa::class, ['debt' => $this->debt])
            ->call('show', 'request')
            ->set('analysisNotes', 'Sem resposta após 3 contatos.')
            ->set('evidence', UploadedFile::fake()->create('analise.pdf', 10, 'application/pdf'))
            ->call('requestNegativation')
            ->assertHasNoErrors()->assertSee('Negativação enviada para aprovação.')
            ->assertDontSee('Aprovar'); // the legal analyst is not an approver

        $record = $this->debt->serasaRecords()->sole();
        $this->assertSame('analise.pdf', $record->evidence_original_name);
        Storage::disk('private')->assertExists($record->evidence_path);
        $this->get(route('legal.serasa-evidence', $record))->assertOk();

        $tab->call('decide', $record->id, true)->assertSee('Somente gestores');

        // A manager cannot approve their own request.
        $own = $this->legal()->requestSerasa($other = $this->debt('Resp Souza'), 'Análise do gestor.', $this->manager);
        $this->actingAs($this->manager);
        Livewire::test(Serasa::class, ['debt' => $other])->call('show', "approve:{$own->id}")->call('decide', $own->id, true)->assertSee('segregação de funções');
        $this->assertSame(SerasaRecord::STATUS_PENDING_REVIEW, $own->fresh()->status);

        Livewire::test(Serasa::class, ['debt' => $this->debt])->assertSee('Aprovar')
            ->call('show', "reject:{$record->id}")->call('decide', $record->id, false)->assertHasErrors('notes')
            ->call('show', "approve:{$record->id}")->set('notes', 'Ok.')->call('decide', $record->id, true)->assertSee('Negativação aprovada.');
        $this->assertSame(SerasaRecord::STATUS_APPROVED, $record->fresh()->status);

        $this->actingAs($this->lawyer);
        Livewire::test(Serasa::class, ['debt' => $this->debt])
            ->call('show', "include:{$record->id}")->call('registerInclusion', $record->id)->assertSee('Inclusão registrada.')
            ->call('show', "exclude:{$record->id}")->set('notes', 'Acordo quitado.')->call('registerExclusion', $record->id)->assertSee('Exclusão registrada.');
        $this->assertSame(SerasaRecord::STATUS_EXCLUDED, $record->fresh()->status);

        Livewire::test(Serasa::class, ['debt' => $other])->call('show', 'skip')->set('notes', 'x')->call('skipNegativation')->assertSee('Já existe um registro Serasa em aberto');
    }

    public function test_notice_tab_flow_with_checklist_and_private_document(): void
    {
        $this->actingAs($this->lawyer);
        $tab = Livewire::test(Notices::class, ['debt' => $this->debt])
            ->call('show', 'draft')->set('checked', ['enrollment_contract'])->set('notes', 'Primeira notificação.')->call('draft')
            ->assertSee('Rascunho criado.');
        $notice = $this->debt->extrajudicialNotices()->sole();

        $tab->call('show', "send:{$notice->id}")
            ->set('document', UploadedFile::fake()->create('notificacao.pdf', 10, 'application/pdf'))
            ->set('deliveryMethod', 'mail_ar')->set('responseDeadline', '2026-10-30')
            ->call('send', $notice->id)->assertSee('Documentos pendentes no checklist');
        $this->assertSame([], Storage::disk('private')->allFiles('legal/notices')); // refused upload is not kept

        $tab->call('show', "checklist:{$notice->id}")->assertSet('checked', ['enrollment_contract'])
            ->set('checked', array_keys(config('legal.notice_checklist')))->call('saveChecklist', $notice->id)->assertSee('Checklist atualizado.')
            ->call('show', "send:{$notice->id}")
            ->set('document', UploadedFile::fake()->create('notificacao.pdf', 10, 'application/pdf'))
            ->set('deliveryMethod', 'mail_ar')->set('trackingCode', 'AR123')->set('responseDeadline', '2026-10-30')
            ->call('send', $notice->id)->assertHasNoErrors()->assertSee('Envio registrado.');

        $notice->refresh();
        $this->assertSame(ExtrajudicialNotice::STATUS_SENT, $notice->status);
        Storage::disk('private')->assertExists($notice->notice_path);

        $tab->call('show', "delivered:{$notice->id}")->call('markDelivered', $notice->id)->assertSee('Entrega registrada.')
            ->call('show', "response:{$notice->id}")->set('notes', 'Responsável propôs acordo.')->call('registerResponse', $notice->id)->assertSee('Resposta registrada.');
        $this->assertSame(ExtrajudicialNotice::STATUS_RESPONDED, $notice->fresh()->status);

        $draft = $this->legal()->draftNotice($this->debt, [], $this->lawyer);
        $tab->call('show', "cancel:{$draft->id}")->set('notes', 'Duplicada.')->call('cancel', $draft->id)->assertSee('Rascunho cancelado.');
        $this->assertSame(ExtrajudicialNotice::STATUS_CANCELLED, $draft->fresh()->status);
    }

    public function test_judicial_tab_and_case_page_flow(): void
    {
        $this->actingAs($this->lawyer);
        Livewire::test(Judicial::class, ['debt' => $this->debt])
            ->call('show', 'review')->set('reviewNotes', 'Valor alto, sem acordo.')->call('openReview')->assertSee('Análise judicial aberta.')
            ->assertDontSee('Aprovar ajuizamento');
        $case = $this->debt->judicialCases()->sole();

        // A manager cannot decide a review they opened themselves.
        $own = $this->legal()->openJudicialReview($other = $this->debt('Resp Souza'), 'Gestor pediu.', $this->manager);
        $this->actingAs($this->manager);
        Livewire::test(Judicial::class, ['debt' => $other])->call('show', "approve-filing:{$own->id}")->set('stageNotes', 'Ok.')->call('decideReview', $own->id, true)->assertSee('segregação de funções');

        Livewire::test(Judicial::class, ['debt' => $this->debt])->assertSee('Aprovar ajuizamento')
            ->call('show', "approve-filing:{$case->id}")->set('stageNotes', 'Fundamentado.')->call('decideReview', $case->id, true)->assertSee('Ajuizamento aprovado.');
        $this->assertSame(JudicialCase::STAGE_FILING_APPROVED, $case->fresh()->stage);

        $this->actingAs($this->lawyer);
        $page = Livewire::test(CaseShow::class, ['case' => $case->fresh()])
            ->call('show', "filing:{$case->id}")->set('lawyerName', 'Dra. Lia')->set('court', '1ª Vara Cível')->set('caseNumber', '0001234-56.2026')
            ->call('registerFiling', $case->id)->assertSee('Ajuizamento registrado.')
            ->call('show', 'event')->set('eventType', JudicialCaseEvent::TYPE_EXPENSE)->set('eventTitle', 'Custas iniciais')->set('amount', '1.234,56')
            ->call('addEvent')->assertSee('Evento lançado.')
            ->call('show', 'event')->set('eventType', JudicialCaseEvent::TYPE_EXPENSE)->set('eventTitle', 'Inválida')->set('amount', 'abc')
            ->call('addEvent')->assertHasErrors('amount')
            ->call('show', 'event')->set('eventType', JudicialCaseEvent::TYPE_DEADLINE)->set('eventTitle', 'Contestação')->set('occursAt', '2026-10-25T18:00')
            ->call('addEvent')->assertSee('Evento lançado.');

        $this->assertSame(JudicialCase::STAGE_FILED, $case->fresh()->stage);
        $this->assertSame(123456, $case->events()->where('type', JudicialCaseEvent::TYPE_EXPENSE)->sole()->amount_cents);
        $deadline = $case->events()->where('type', JudicialCaseEvent::TYPE_DEADLINE)->sole();

        $page->call('completeEvent', $deadline->id)->assertSee('Evento concluído.')
            ->call('show', "close:{$case->id}")->set('outcome', 'Acordo judicial')->call('closeCase', $case->id)->assertSee('Caso encerrado.');
        $this->assertNotNull($deadline->fresh()->completed_at);
        $this->assertSame(JudicialCase::STAGE_CLOSED, $case->fresh()->stage);
    }

    public function test_ids_from_another_debt_or_case_are_rejected(): void
    {
        $other = $this->debt('Resp Souza');
        $serasa = $this->legal()->requestSerasa($other, 'Análise.', $this->lawyer);
        $notice = $this->legal()->draftNotice($other, [], $this->lawyer);
        $otherCase = $this->filedCase($other);
        $event = $this->legal()->addCaseEvent($otherCase, ['type' => JudicialCaseEvent::TYPE_DEADLINE, 'title' => 'Prazo', 'occurs_at' => '2026-10-25 10:00'], $this->lawyer);
        $case = $this->filedCase($this->debt);

        $this->actingAs($this->manager);
        Livewire::test(Serasa::class, ['debt' => $this->debt])->call('decide', $serasa->id, true)->assertNotFound();
        Livewire::test(Notices::class, ['debt' => $this->debt])->set('notes', 'x')->call('cancel', $notice->id)->assertNotFound();
        Livewire::test(Judicial::class, ['debt' => $this->debt])->set('outcome', 'x')->call('closeCase', $otherCase->id)->assertNotFound();
        Livewire::test(CaseShow::class, ['case' => $case])->call('completeEvent', $event->id)->assertNotFound();
        Livewire::test(CaseShow::class, ['case' => $case])->set('outcome', 'x')->call('closeCase', $otherCase->id)->assertNotFound();

        $this->assertSame(SerasaRecord::STATUS_PENDING_REVIEW, $serasa->fresh()->status);
        $this->assertNull($event->fresh()->completed_at);
        $this->assertSame(JudicialCase::STAGE_FILED, $otherCase->fresh()->stage);
    }

    public function test_desk_lists_deadlines_pending_decisions_and_approved_steps(): void
    {
        $case = $this->filedCase($this->debt);
        $this->legal()->addCaseEvent($case, ['type' => JudicialCaseEvent::TYPE_HEARING, 'title' => 'Audiência atrasada', 'occurs_at' => '2026-10-18 14:00'], $this->lawyer);
        $this->legal()->addCaseEvent($case, ['type' => JudicialCaseEvent::TYPE_DEADLINE, 'title' => 'Prazo distante', 'occurs_at' => '2026-12-01 14:00'], $this->lawyer);
        $pending = $this->legal()->requestSerasa($this->debt('Resp Pendente'), 'Análise.', $this->lawyer);
        $approved = $this->legal()->requestSerasa($this->debt('Resp Aprovado'), 'Análise.', $this->lawyer);
        $this->legal()->decideSerasa($approved, true, $this->manager);

        $this->actingAs($this->lawyer);
        Livewire::test(Desk::class)
            ->assertSee('Audiência atrasada')->assertDontSee('Prazo distante')
            ->assertSeeHtml('font-medium text-danger')
            ->assertSee('Resp Pendente')->assertSee('Negativação Serasa')
            ->assertSee('Resp Aprovado')->assertSee('Registrar inclusão no Serasa')
            ->assertSee(route('app.legal.cases.show', $case))
            ->assertSee(route('app.debts.show', ['debt' => $pending->debt_id, 'aba' => 'serasa']), false);

        $this->actingAs($this->user('collector', 'Cob'));
        Livewire::test(Desk::class)->assertForbidden();
    }
}
