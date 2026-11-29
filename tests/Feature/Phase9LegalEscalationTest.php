<?php

namespace Tests\Feature;

use App\Filament\Pages\LegalWorkspace;
use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Filament\Resources\Debts\RelationManagers\ExtrajudicialNoticesRelationManager;
use App\Filament\Resources\Debts\RelationManagers\JudicialCasesRelationManager;
use App\Filament\Resources\Debts\RelationManagers\SerasaRecordsRelationManager;
use App\Filament\Resources\JudicialCases\Pages\ListJudicialCases;
use App\Filament\Resources\JudicialCases\Pages\ViewJudicialCase;
use App\Filament\Resources\JudicialCases\RelationManagers\EventsRelationManager;
use App\Models\AuditLog;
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
use DomainException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase9LegalEscalationTest extends TestCase
{
    use RefreshDatabase;

    private LegalEscalationService $legal;

    private School $school;

    private Debt $debt;

    private User $lawyer;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00'));

        $this->legal = app(LegalEscalationService::class);
        $this->school = School::factory()->create(['name' => 'Escola A']);
        $this->debt = $this->debt();
        $this->lawyer = $this->user('legal');
        $this->manager = $this->user('manager');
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

    private function debt(array $attributes = []): Debt
    {
        return Debt::create([
            'school_id' => $this->school->id,
            'student_id' => Student::create(['school_id' => $this->school->id, 'name' => 'Aluno', 'enrollment_code' => uniqid('RA-'), 'status' => 'active'])->id,
            'guardian_id' => Guardian::create(['school_id' => $this->school->id, 'name' => 'Resp Silva', 'document' => (string) random_int(10000000000, 99999999999), 'document_type' => 'cpf'])->id,
            'principal_cents' => 100000,
            'status' => Debt::STATUS_ACTIVE_COLLECTION,
            ...$attributes,
        ]);
    }

    private function assertBlocked(callable $call, string $messageFragment): void
    {
        try {
            $call();
            $this->fail("Expected DomainException containing '{$messageFragment}'.");
        } catch (DomainException $e) {
            $this->assertStringContainsString($messageFragment, $e->getMessage());
        }
    }

    private function fullChecklist(): array
    {
        return array_fill_keys(array_keys(config('legal.notice_checklist')), true);
    }

    // ---- Serasa ----

    public function test_serasa_flow_requires_a_different_approver_and_is_audited(): void
    {
        $record = $this->legal->requestSerasa($this->debt, 'Sem resposta após 3 contatos.', $this->lawyer);

        $this->assertBlocked(fn () => $this->legal->requestSerasa($this->debt, 'Outra', $this->lawyer), 'Já existe um registro Serasa em aberto');
        $this->assertBlocked(fn () => $this->legal->decideSerasa($record, true, $this->lawyer), 'Somente gestores');
        $this->assertBlocked(fn () => $this->legal->includeSerasa($record, CarbonImmutable::today(), $this->lawyer), 'Somente negativações aprovadas');

        $selfRequested = $this->legal->requestSerasa($this->debt(), 'Análise do gestor', $this->manager);
        $this->assertBlocked(fn () => $this->legal->decideSerasa($selfRequested, true, $this->manager), 'segregação de funções');

        $this->legal->decideSerasa($record, true, $this->manager, 'Ok');
        $this->assertBlocked(fn () => $this->legal->includeSerasa($record->fresh(), CarbonImmutable::tomorrow(), $this->lawyer), 'futuro');
        $this->legal->includeSerasa($record->fresh(), CarbonImmutable::today(), $this->lawyer);
        $this->assertBlocked(fn () => $this->legal->excludeSerasa($record->fresh(), CarbonImmutable::today(), '', $this->lawyer), 'motivo');
        $excluded = $this->legal->excludeSerasa($record->fresh(), CarbonImmutable::today(), 'Dívida quitada', $this->lawyer);

        $this->assertSame(SerasaRecord::STATUS_EXCLUDED, $excluded->status);
        $this->assertSame(
            ['serasa_requested', 'serasa_approved', 'serasa_included', 'serasa_excluded'],
            AuditLog::where('auditable_type', $record->getMorphClass())->where('auditable_id', $record->id)->orderBy('id')->pluck('event')->all(),
        );
    }

    public function test_serasa_is_blocked_on_held_or_closed_debts_and_skip_needs_justification(): void
    {
        $disputed = $this->debt(['is_disputed' => true]);
        $settled = $this->debt(['status' => Debt::STATUS_SETTLED]);

        $this->assertBlocked(fn () => $this->legal->requestSerasa($disputed, 'x', $this->lawyer), 'Cobrança pausada');
        $this->assertBlocked(fn () => $this->legal->requestSerasa($settled, 'x', $this->lawyer), 'encerrada');
        $this->assertBlocked(fn () => $this->legal->skipSerasa($this->debt, ' ', $this->lawyer), 'justificativa');

        // A dispute raised after approval also blocks the inclusion.
        $record = $this->legal->requestSerasa($this->debt, 'Análise', $this->lawyer);
        $this->legal->decideSerasa($record, true, $this->manager);
        $this->debt->update(['is_disputed' => true]);
        $this->assertBlocked(fn () => $this->legal->includeSerasa($record->fresh(), CarbonImmutable::today(), $this->lawyer), 'Cobrança pausada');

        $this->assertSame(SerasaRecord::STATUS_SKIPPED, $this->legal->skipSerasa($this->debt(), 'Valor baixo; acordo em curso.', $this->lawyer)->status);
    }

    public function test_only_legal_team_operates(): void
    {
        foreach (['collector', 'finance'] as $role) {
            $this->assertBlocked(fn () => $this->legal->requestSerasa($this->debt, 'x', $this->user($role)), 'equipe jurídica');
        }
        $this->assertBlocked(fn () => $this->legal->openJudicialReview($this->debt, 'x', $this->user('school_viewer', $this->school)), 'equipe jurídica');
    }

    // ---- Notices ----

    public function test_notice_needs_complete_checklist_document_and_a_later_deadline(): void
    {
        $notice = $this->legal->draftNotice($this->debt, ['debt_statement' => true, 'unknown_key' => true], $this->lawyer);
        $this->assertArrayNotHasKey('unknown_key', $notice->document_checklist);

        $send = ['notice_path' => 'legal/notices/n.pdf', 'delivery_method' => 'mail_ar', 'sent_on' => '2026-10-20', 'response_deadline' => '2026-10-30'];
        $this->assertBlocked(fn () => $this->legal->sendNotice($notice, $send, $this->lawyer), 'Documentos pendentes');

        $notice = $this->legal->updateNoticeChecklist($notice, $this->fullChecklist(), $this->lawyer);
        $this->assertBlocked(fn () => $this->legal->sendNotice($notice, ['notice_path' => null] + $send, $this->lawyer), 'Anexe a notificação');
        $this->assertBlocked(fn () => $this->legal->sendNotice($notice, ['delivery_method' => 'pigeon'] + $send, $this->lawyer), 'meio de envio');
        $this->assertBlocked(fn () => $this->legal->sendNotice($notice, ['response_deadline' => '2026-10-20'] + $send, $this->lawyer), 'posterior ao envio');

        $notice = $this->legal->sendNotice($notice, $send, $this->lawyer);
        $this->assertBlocked(fn () => $this->legal->cancelNotice($notice, 'x', $this->lawyer), 'Somente rascunhos');
        $this->assertBlocked(fn () => $this->legal->markNoticeDelivered($notice, CarbonImmutable::parse('2026-10-19'), $this->lawyer), 'anterior ao envio');

        $notice = $this->legal->markNoticeDelivered($notice, CarbonImmutable::today(), $this->lawyer);
        $notice = $this->legal->registerNoticeResponse($notice, CarbonImmutable::today(), 'Responsável pediu boleto.', $this->lawyer);

        $this->assertSame(ExtrajudicialNotice::STATUS_RESPONDED, $notice->status);
        $this->assertSame('2026-10-30', $notice->response_deadline->toDateString());
    }

    // ---- Judicial ----

    public function test_judicial_review_is_separate_from_filing(): void
    {
        $case = $this->legal->openJudicialReview($this->debt, 'Valor relevante, sem acordo.', $this->lawyer);

        $this->assertBlocked(fn () => $this->legal->openJudicialReview($this->debt, 'x', $this->lawyer), 'Já existe um caso judicial');
        $this->assertBlocked(fn () => $this->legal->registerFiling($case, ['lawyer_name' => 'Dra. X', 'court' => '1ª Vara', 'case_number' => '123', 'filed_on' => '2026-10-20'], $this->lawyer), 'precisa ser aprovado');
        $this->assertBlocked(fn () => $this->legal->addCaseEvent($case, ['type' => 'deadline', 'title' => 'x', 'occurs_at' => '2026-10-25'], $this->lawyer), 'aprovados ou ajuizados');

        $case = $this->legal->decideJudicialReview($case, true, 'Documentação completa.', $this->manager);
        $this->assertSame(JudicialCase::STAGE_FILING_APPROVED, $case->stage);

        $this->assertBlocked(fn () => $this->legal->registerFiling($case, ['lawyer_name' => 'Dra. X', 'court' => '', 'case_number' => '123', 'filed_on' => '2026-10-20'], $this->lawyer), 'vara/tribunal');
        $case = $this->legal->registerFiling($case, ['lawyer_name' => 'Dra. X', 'lawyer_oab' => 'SP 1', 'court' => '1ª Vara Cível', 'case_number' => '0001234-56.2026.8.26.0100', 'filed_on' => '2026-10-20'], $this->lawyer);
        $this->assertSame(JudicialCase::STAGE_FILED, $case->stage);

        $this->assertBlocked(fn () => $this->legal->addCaseEvent($case, ['type' => 'expense', 'title' => 'Custas', 'occurs_at' => '2026-10-20'], $this->lawyer), 'valor da despesa');
        $this->legal->addCaseEvent($case, ['type' => 'expense', 'title' => 'Custas', 'occurs_at' => '2026-10-20', 'amount_cents' => 25000], $this->lawyer);
        $deadline = $this->legal->addCaseEvent($case, ['type' => 'deadline', 'title' => 'Réplica', 'occurs_at' => '2026-10-25 18:00'], $this->lawyer);

        $this->assertSame(25000, $case->expensesCents());
        $this->assertNull($deadline->completed_at);
        $this->assertNotNull($this->legal->completeCaseEvent($deadline, $this->lawyer)->completed_at);
        $this->assertBlocked(fn () => $this->legal->completeCaseEvent($deadline->fresh(), $this->lawyer), 'não está pendente');

        $closed = $this->legal->closeJudicialCase($case, 'Acordo judicial', CarbonImmutable::today(), $this->lawyer);
        $this->assertSame(JudicialCase::STAGE_CLOSED, $closed->stage);
    }

    public function test_decision_not_to_file_closes_the_review_and_allows_a_new_one(): void
    {
        $case = $this->legal->openJudicialReview($this->debt, 'Análise', $this->lawyer);
        $this->assertBlocked(fn () => $this->legal->decideJudicialReview($case, false, '', $this->manager), 'fundamentação');

        $this->assertSame(JudicialCase::STAGE_NOT_FILED, $this->legal->decideJudicialReview($case, false, 'Custo maior que o débito.', $this->manager)->stage);
        $this->assertSame(JudicialCase::STAGE_REVIEW, $this->legal->openJudicialReview($this->debt, 'Nova análise', $this->lawyer)->stage);
    }

    // ---- Workspace ----

    public function test_workspace_lists_pending_reviews_and_deadlines_inside_the_window(): void
    {
        $serasa = $this->legal->requestSerasa($this->debt, 'Análise', $this->lawyer);
        $case = $this->legal->decideJudicialReview($this->legal->openJudicialReview($this->debt(), 'x', $this->lawyer), true, 'ok', $this->manager);
        $overdue = $this->legal->addCaseEvent($case, ['type' => 'hearing', 'title' => 'Audiência passada', 'occurs_at' => '2026-10-18 14:00'], $this->lawyer);
        $soon = $this->legal->addCaseEvent($case, ['type' => 'deadline', 'title' => 'Contestação', 'occurs_at' => '2026-10-27 18:00'], $this->lawyer);
        $this->legal->addCaseEvent($case, ['type' => 'deadline', 'title' => 'Longe', 'occurs_at' => '2026-11-15 18:00'], $this->lawyer);
        $this->legal->addCaseEvent($case, ['type' => 'movement', 'title' => 'Juntada', 'occurs_at' => '2026-10-19 10:00'], $this->lawyer);

        $notice = $this->legal->updateNoticeChecklist($this->legal->draftNotice($this->debt, [], $this->lawyer), $this->fullChecklist(), $this->lawyer);
        $this->legal->sendNotice($notice, ['notice_path' => 'n.pdf', 'delivery_method' => 'email', 'sent_on' => '2026-10-10', 'response_deadline' => '2026-10-22'], $this->lawyer);

        $w = $this->legal->workspace(CarbonImmutable::today());

        $this->assertSame([$serasa->id], $w['serasa_reviews']->pluck('id')->all());
        $this->assertSame([$case->id], $w['approved_filings']->pluck('id')->all());
        $this->assertSame([$overdue->id, $soon->id], $w['case_deadlines']->pluck('id')->all());
        $this->assertSame([$notice->id], $w['notice_deadlines']->pluck('id')->all());

        $this->actingAs($this->lawyer);
        Livewire::test(LegalWorkspace::class)->assertOk()->assertSee('Audiência passada')->assertSee('Contestação')->assertDontSee('Longe');
    }

    // ---- UI and access ----

    public function test_debt_view_actions_run_through_the_service(): void
    {
        $this->actingAs($this->lawyer);
        Livewire::test(SerasaRecordsRelationManager::class, ['ownerRecord' => $this->debt, 'pageClass' => ViewDebt::class])
            ->callAction(TestAction::make('requestSerasa')->table(), data: ['analysis_notes' => 'Sem retorno.'])
            ->assertNotified('Negativação enviada para aprovação');
        $record = SerasaRecord::sole();

        // The requester sees no approve button; the manager does.
        Livewire::test(SerasaRecordsRelationManager::class, ['ownerRecord' => $this->debt, 'pageClass' => ViewDebt::class])
            ->assertActionHidden(TestAction::make('approve')->table($record));
        $this->actingAs($this->manager);
        Livewire::test(SerasaRecordsRelationManager::class, ['ownerRecord' => $this->debt, 'pageClass' => ViewDebt::class])
            ->callAction(TestAction::make('approve')->table($record), data: ['notes' => 'Ok']);
        $this->assertSame(SerasaRecord::STATUS_APPROVED, $record->fresh()->status);

        $this->actingAs($this->lawyer);
        Livewire::test(ExtrajudicialNoticesRelationManager::class, ['ownerRecord' => $this->debt, 'pageClass' => ViewDebt::class])
            ->callAction(TestAction::make('draftNotice')->table(), data: ['checked' => ['debt_statement']])
            ->assertNotified('Rascunho criado');
        $this->assertSame(['debt_statement'], array_keys(array_filter(ExtrajudicialNotice::sole()->document_checklist)));

        Livewire::test(JudicialCasesRelationManager::class, ['ownerRecord' => $this->debt, 'pageClass' => ViewDebt::class])
            ->callAction(TestAction::make('openReview')->table(), data: ['review_notes' => 'Fundamentos'])
            ->assertNotified('Análise judicial aberta');
        $case = JudicialCase::sole();

        $this->actingAs($this->manager);
        Livewire::test(ViewJudicialCase::class, ['record' => $case->id])
            ->callAction('approveFiling', data: ['notes' => 'Aprovado'])
            ->assertNotified('Ajuizamento aprovado');

        $this->actingAs($this->lawyer);
        Livewire::test(EventsRelationManager::class, ['ownerRecord' => $case->fresh(), 'pageClass' => ViewJudicialCase::class])
            ->callAction(TestAction::make('addEvent')->table(), data: ['type' => 'expense', 'title' => 'Custas', 'occurs_at' => '2026-10-20 10:00', 'amount' => '123.45'])
            ->assertNotified('Evento lançado');
        $this->assertSame(12345, JudicialCaseEvent::sole()->amount_cents);

        // The case pages render with the new tabs (debt access itself is a Shield permission).
        foreach (['ViewAny:Debt', 'View:Debt'] as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }
        Role::findByName('legal')->givePermissionTo(['ViewAny:Debt', 'View:Debt']);
        Livewire::test(ViewDebt::class, ['record' => $this->debt->id])->assertOk();
        Livewire::test(ListJudicialCases::class)->assertOk()->assertSee('Resp Silva');
    }

    public function test_legal_records_are_hidden_from_non_legal_users(): void
    {
        $case = $this->legal->openJudicialReview($this->debt, 'x', $this->lawyer);
        Storage::fake('private');
        Storage::disk('private')->put('legal/serasa/e.pdf', 'pdf');
        $serasa = $this->legal->requestSerasa($this->debt, 'x', $this->lawyer, 'legal/serasa/e.pdf', 'e.pdf');

        foreach (['collector', 'finance'] as $role) {
            $user = $this->user($role);
            $this->actingAs($user);
            $this->assertFalse(SerasaRecordsRelationManager::canViewForRecord($this->debt, ViewDebt::class), $role);
            $this->assertFalse(JudicialCasesRelationManager::canViewForRecord($this->debt, ViewDebt::class), $role);
            $this->assertFalse(LegalWorkspace::canAccess(), $role);
            Livewire::test(ListJudicialCases::class)->assertForbidden();
            $this->get(route('legal.serasa-evidence', $serasa))->assertForbidden();
        }

        $viewer = $this->user('school_viewer', $this->school);
        $this->assertFalse($viewer->can('view', $case));
        $this->actingAs($viewer)->get(route('legal.serasa-evidence', $serasa))->assertForbidden();

        $this->actingAs($this->lawyer)->get(route('legal.serasa-evidence', $serasa))->assertOk();
        $this->assertTrue(AuditLog::where('event', 'serasa_evidence_downloaded')->exists());
    }
}
