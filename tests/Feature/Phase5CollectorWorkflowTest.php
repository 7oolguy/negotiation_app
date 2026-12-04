<?php

namespace Tests\Feature;

use App\Livewire\App\CollectorDesk;
use App\Livewire\App\Debts\Show as DebtShow;
use App\Models\AuditLog;
use App\Models\CollectionAction;
use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\DebtAssignment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\DebtLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase5CollectorWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function createDebtForSchool(School $school, array $overrides = []): Debt
    {
        $student = Student::create([
            'school_id' => $school->id,
            'name' => 'Aluno '.fake()->firstName(),
            'enrollment_code' => 'RA-'.fake()->unique()->numerify('#####'),
            'status' => 'active',
        ]);

        $guardian = Guardian::create([
            'school_id' => $school->id,
            'name' => 'Responsável '.fake()->lastName(),
            'document' => fake()->unique()->numerify('###########'),
            'document_type' => 'cpf',
        ]);

        return Debt::create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'guardian_id' => $guardian->id,
            'external_reference' => 'ERP-'.fake()->unique()->numerify('#####'),
            'principal_cents' => 200000,
            'interest_cents' => 5000,
            'fine_cents' => 4000,
            'correction_cents' => 0,
            'stage' => Debt::STAGE_COLLECTION,
            ...$overrides,
        ]);
    }

    private function createUserWithRole(string $roleName, array $permissions = [], ?School $school = null): User
    {
        $role = Role::firstOrCreate(['name' => $roleName]);

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        if ($permissions !== []) {
            $role->givePermissionTo($permissions);
        }

        $user = User::factory()->create();
        $user->assignRole($role);

        if ($school !== null) {
            $user->schools()->attach($school);
        }

        return $user;
    }

    public function test_internal_notes_are_flagged_and_excluded_from_school_facing_queries_and_policies(): void
    {
        $schoolA = School::factory()->create(['name' => 'Escola A']);
        $debtA = $this->createDebtForSchool($schoolA);

        $collector = $this->createUserWithRole('collector', ['ViewAny:Debt', 'View:Debt']);
        $schoolViewerA = $this->createUserWithRole(
            'school_viewer',
            ['ViewAny:Debt', 'View:Debt', 'Create:Debt', 'Update:Debt', 'Delete:Debt'],
            $schoolA,
        );

        $service = app(DebtLifecycleService::class);

        $publicAction = $service->logAction($debtA, [
            'channel' => CollectionAction::CHANNEL_WHATSAPP,
            'outcome' => 'contacted',
            'notes' => 'Mensagem enviada ao responsável.',
            'is_internal' => false,
        ], $collector);

        $flaggedInternal = $service->logAction($debtA, [
            'channel' => CollectionAction::CHANNEL_PHONE,
            'outcome' => 'note',
            'notes' => 'Avaliação jurídica confidencial.',
            'is_internal' => true,
        ], $collector);

        // channel=internal_note must automatically force is_internal=true even if caller passes false.
        $autoInternal = $service->logAction($debtA, [
            'channel' => CollectionAction::CHANNEL_INTERNAL_NOTE,
            'outcome' => 'note',
            'notes' => 'Nota interna automática.',
            'is_internal' => false,
        ], $collector);

        $this->assertTrue($autoInternal->is_internal);

        // School-facing queries strictly exclude internal notes.
        $visibleIdsForSchool = CollectionAction::forUser($schoolViewerA)->pluck('id')->all();
        $this->assertSame([$publicAction->id], $visibleIdsForSchool);
        $this->assertSame([$publicAction->id], $debtA->publicCollectionActions()->pluck('id')->all());

        // Internal collector sees all 3 actions.
        $this->assertCount(3, CollectionAction::forUser($collector)->get());

        // Policy defense-in-depth: school_viewer can view public action, never internal actions, and is read-only.
        $this->assertTrue($schoolViewerA->can('view', $publicAction));
        $this->assertFalse($schoolViewerA->can('view', $flaggedInternal));
        $this->assertFalse($schoolViewerA->can('view', $autoInternal));
        $this->assertFalse($schoolViewerA->can('create', CollectionAction::class));
        $this->assertFalse($schoolViewerA->can('update', $publicAction));
        $this->assertFalse($schoolViewerA->can('delete', $publicAction));
        $this->assertFalse($schoolViewerA->can('create', Debt::class));
        $this->assertFalse($schoolViewerA->can('update', $debtA));
        $this->assertFalse($schoolViewerA->can('create', DebtAssignment::class));
        $this->assertFalse($schoolViewerA->can('create', CollectionTask::class));
    }

    public function test_school_viewer_timeline_and_private_evidence_enforce_school_isolation_and_internal_exclusion(): void
    {
        Storage::fake('private');

        $schoolA = School::factory()->create(['name' => 'Escola A']);
        $schoolB = School::factory()->create(['name' => 'Escola B']);

        $debtA = $this->createDebtForSchool($schoolA);
        $debtB = $this->createDebtForSchool($schoolB);

        $collector = $this->createUserWithRole('collector', ['ViewAny:Debt', 'View:Debt']);
        $schoolViewerA = $this->createUserWithRole('school_viewer', ['ViewAny:Debt', 'View:Debt'], $schoolA);

        Storage::disk('private')->put('collection-evidence/public-proof.pdf', 'public-proof-bytes');
        Storage::disk('private')->put('collection-evidence/internal-memo.pdf', 'internal-memo-bytes');
        Storage::disk('private')->put('collection-evidence/school-b-proof.pdf', 'school-b-bytes');

        $service = app(DebtLifecycleService::class);

        $publicActionA = $service->logAction($debtA, [
            'channel' => CollectionAction::CHANNEL_WHATSAPP,
            'outcome' => 'message_sent',
            'notes' => 'Comprovante de envio público.',
            'evidence_path' => 'collection-evidence/public-proof.pdf',
            'evidence_original_name' => 'comprovante.pdf',
        ], $collector);

        $internalActionA = $service->logAction($debtA, [
            'channel' => CollectionAction::CHANNEL_INTERNAL_NOTE,
            'outcome' => 'note',
            'notes' => 'Estratégia interna confidencial.',
            'evidence_path' => 'collection-evidence/internal-memo.pdf',
            'evidence_original_name' => 'interno.pdf',
        ], $collector);

        $publicActionB = $service->logAction($debtB, [
            'channel' => CollectionAction::CHANNEL_WHATSAPP,
            'outcome' => 'message_sent',
            'notes' => 'Contato da Escola B.',
            'evidence_path' => 'collection-evidence/school-b-proof.pdf',
            'evidence_original_name' => 'escola-b.pdf',
        ], $collector);

        // Unauthenticated requests to private evidence are redirected.
        $this->get(route('collection-actions.evidence', $publicActionA))->assertRedirect();

        // Acting as School A viewer:
        $this->actingAs($schoolViewerA);

        // Portal timeline of School A debt shows ONLY the public action; School B debt does not exist for them.
        $this->get(route('portal.debts.show', $debtA))
            ->assertOk()
            ->assertSee('Comprovante de envio público.')
            ->assertDontSee('Estratégia interna confidencial.');
        $this->get(route('portal.debts.show', $debtB))->assertNotFound();

        // School users never enter /admin nor the staff case page (sent back to the portal).
        $this->get('/admin')->assertForbidden();
        $this->get(route('app.debts.show', $debtA))->assertRedirect(route('portal.dashboard'));

        // Evidence downloads: allowed for School A public, forbidden for School A internal & School B.
        $this->get(route('collection-actions.evidence', $publicActionA))->assertOk();
        $this->get(route('collection-actions.evidence', $internalActionA))->assertForbidden();
        $this->get(route('collection-actions.evidence', $publicActionB))->assertForbidden();

        // Authorized download is recorded in audit_logs (user, action, debt_id, IP); denied downloads are not.
        $downloadLog = AuditLog::query()
            ->where('event', 'collection_evidence_downloaded')
            ->where('auditable_type', CollectionAction::class)
            ->where('auditable_id', $publicActionA->id)
            ->first();

        $this->assertNotNull($downloadLog);
        $this->assertSame($schoolViewerA->id, $downloadLog->user_id);
        $this->assertSame($debtA->id, $downloadLog->metadata['debt_id'] ?? null);
        $this->assertNotEmpty($downloadLog->metadata['ip'] ?? null);

        $this->assertDatabaseMissing('audit_logs', [
            'event' => 'collection_evidence_downloaded',
            'auditable_type' => CollectionAction::class,
            'auditable_id' => $internalActionA->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'event' => 'collection_evidence_downloaded',
            'auditable_type' => CollectionAction::class,
            'auditable_id' => $publicActionB->id,
        ]);

        // School viewer cannot access the collector desk (with its tasks of the day).
        $this->assertFalse(Gate::allows('use-collector-desk'));
        $this->get(route('app.desk'))->assertRedirect(route('portal.dashboard'));
    }

    public function test_collector_desk_portfolio_todays_tasks_and_contact_log_respect_disputed_pause(): void
    {
        $school = School::factory()->create();
        $debtActive = $this->createDebtForSchool($school, ['stage' => Debt::STAGE_COLLECTION]);
        $debtDisputed = $this->createDebtForSchool($school, [
            'stage' => Debt::STAGE_COLLECTION,
            'situation' => Debt::SITUATION_SUSPENDED,
            'suspension_reason' => 'disputed',
        ]);
        $debtOtherCollector = $this->createDebtForSchool($school, ['stage' => Debt::STAGE_COLLECTION]);

        $manager = $this->createUserWithRole('manager', ['ViewAny:Debt', 'View:Debt', 'Update:Debt']);
        $collector1 = $this->createUserWithRole('collector', ['ViewAny:Debt', 'View:Debt']);
        $collector2 = $this->createUserWithRole('collector', ['ViewAny:Debt', 'View:Debt']);

        $service = app(DebtLifecycleService::class);
        $assignment1 = $service->assignCollector($debtActive, $collector1, $manager);
        $service->assignCollector($debtDisputed, $collector1, $manager);
        $service->assignCollector($debtOtherCollector, $collector2, $manager);

        $todayTask = $service->scheduleTask($debtActive, $collector1, 'Ligar hoje para confirmar boleto', now()->startOfDay()->addHours(10));
        $futureTask = $service->scheduleTask($debtActive, $collector1, 'Retorno semana que vem', now()->addDays(5));
        $otherCollectorTask = $service->scheduleTask($debtOtherCollector, $collector2, 'Tarefa de outro cobrador', now()->startOfDay()->addHours(10));

        $this->actingAs($collector1);

        // Collector 1 sees only their assigned debts on the collector desk.
        $this->get(route('app.desk'))
            ->assertOk()
            ->assertSee($debtActive->guardian->name)
            ->assertSee($debtDisputed->guardian->name)
            ->assertDontSee($debtOtherCollector->guardian->name);

        // Logging a contact from the case page, with a follow-up task.
        Livewire::test(DebtShow::class, ['debt' => $debtActive])
            ->call('open', 'log')
            ->set('channel', CollectionAction::CHANNEL_WHATSAPP)->set('outcome', 'promise_to_pay')
            ->set('isInternal', false)->set('notes', 'Prometeu pagamento até sexta.')
            ->set('followup', true)->set('followupTitle', 'Confirmar pagamento na sexta')
            ->set('followupDueAt', now()->addDays(2)->format('Y-m-d\\TH:i'))
            ->call('logAction')
            ->assertHasNoErrors()
            ->assertSet('flash.tone', 'success');

        $this->assertDatabaseHas('collection_actions', [
            'debt_id' => $debtActive->id,
            'debt_assignment_id' => $assignment1->id,
            'user_id' => $collector1->id,
            'outcome' => 'promise_to_pay',
            'is_internal' => false,
        ]);
        $this->assertDatabaseHas('collection_tasks', [
            'debt_id' => $debtActive->id,
            'assigned_to' => $collector1->id,
            'title' => 'Confirmar pagamento na sexta',
            'status' => CollectionTask::STATUS_PENDING,
        ]);

        // Outbound contact on a disputed debt is blocked and creates no action.
        Livewire::test(DebtShow::class, ['debt' => $debtDisputed])
            ->call('open', 'log')
            ->set('channel', CollectionAction::CHANNEL_PHONE)->set('outcome', 'contacted')
            ->set('isInternal', false)->set('notes', 'Não deveria registrar')
            ->call('logAction')
            ->assertSet('flash.tone', 'danger');

        $this->assertDatabaseMissing('collection_actions', [
            'debt_id' => $debtDisputed->id,
            'notes' => 'Não deveria registrar',
        ]);

        // Tasks of the day on the desk: only Collector 1's due task (not future, not someone else's), completable.
        Livewire::test(CollectorDesk::class)
            ->assertSee('Ligar hoje para confirmar boleto')
            ->assertDontSee('Retorno semana que vem')
            ->assertDontSee('Tarefa de outro cobrador')
            ->call('completeTask', $todayTask->id);

        $todayTask->refresh();
        $this->assertSame(CollectionTask::STATUS_COMPLETED, $todayTask->status);
        $this->assertSame($collector1->id, $todayTask->completed_by);
    }

    public function test_case_page_verifies_the_debt_and_sets_the_responsible(): void
    {
        $school = School::factory()->create();
        $debt = $this->createDebtForSchool($school, ['stage' => Debt::STAGE_VERIFICATION]);

        $admin = $this->createUserWithRole('super_admin', ['ViewAny:Debt', 'View:Debt', 'Update:Debt']);
        $collector = $this->createUserWithRole('collector', ['ViewAny:Debt', 'View:Debt']);

        $this->actingAs($admin);

        // Smoke-check the staff home and the collector desk.
        $this->get(route('app.dashboard'))->assertOk();
        $this->get(route('app.desk'))->assertOk();

        Livewire::test(DebtShow::class, ['debt' => $debt])
            ->assertOk()
            ->assertSee('Conferir e liberar para cobrança') // the next step while in conferência
            ->call('open', 'verify')->set('reason', 'Valores conferidos com a escola')
            ->call('verify')
            ->assertHasNoErrors()->assertSee('Dívida conferida: liberada para cobrança.')
            ->assertSee('Registrar contato')
            ->call('open', 'assign')
            ->set('collectorId', (string) $collector->id)->set('assignNotes', 'Carteira inicial')
            ->call('assign')
            ->assertHasNoErrors()->assertSee('Responsável definido.');

        $debt->refresh();
        $this->assertSame(Debt::STAGE_COLLECTION, $debt->stage);
        $this->assertSame($collector->id, $debt->activeAssignment()->value('collector_id'));
    }
}
