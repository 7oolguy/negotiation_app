<?php

namespace Tests\Unit;

use App\Models\AuditLog;
use App\Models\CollectionAction;
use App\Models\Debt;
use App\Models\DebtAssignment;
use App\Models\Guardian;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Services\DebtLifecycleService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DebtLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    private DebtLifecycleService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(DebtLifecycleService::class);
    }

    private function createDebt(array $overrides = []): Debt
    {
        $school = School::factory()->create();
        $student = Student::create([
            'school_id' => $school->id,
            'name' => 'Lucas Mendes',
            'enrollment_code' => 'RA-'.fake()->unique()->numerify('#####'),
            'status' => 'active',
        ]);
        $guardian = Guardian::create([
            'school_id' => $school->id,
            'name' => 'Fernanda Mendes',
            'document' => fake()->unique()->numerify('###########'),
            'document_type' => 'cpf',
        ]);

        return Debt::create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'guardian_id' => $guardian->id,
            'external_reference' => 'ERP-'.fake()->unique()->numerify('#####'),
            'principal_cents' => 150000,
            'interest_cents' => 1500,
            'fine_cents' => 3000,
            'correction_cents' => 0,
            ...$overrides,
        ]);
    }

    public function test_a_new_debt_starts_in_conferencia_and_moves_forward_with_audit_logs(): void
    {
        $actor = User::factory()->create();
        $debt = $this->createDebt();

        $this->assertSame([Debt::STAGE_VERIFICATION, Debt::SITUATION_OPEN], [$debt->stage, $debt->situation]);

        // Nothing moves forward before conferência.
        $this->assertRefused(fn () => $this->service->advance($debt, 'Sem solução', $actor), 'Confira a dívida');

        $debt = $this->service->verify($debt, $actor);
        $this->assertSame(Debt::STAGE_COLLECTION, $debt->stage);
        $this->assertRefused(fn () => $this->service->verify($debt, $actor), 'já foi conferida');

        $this->assertRefused(fn () => $this->service->advance($debt, '', $actor), 'Informe por que');
        $debt = $this->service->advance($debt, 'Sem resposta após cinco contatos.', $actor);
        $this->assertSame(Debt::STAGE_SERASA, $debt->stage);

        $log = AuditLog::where('auditable_id', $debt->id)->where('event', 'debt_stage_changed')->latest('id')->first();
        $this->assertSame(['stage' => Debt::STAGE_COLLECTION], $log->old_values);
        $this->assertSame('Sem resposta após cinco contatos.', $log->metadata['reason']);
    }

    public function test_stage_never_moves_back_and_stops_at_judicial(): void
    {
        $actor = User::factory()->create();
        $debt = $this->createDebt(['stage' => Debt::STAGE_EXTRAJUDICIAL]);

        // A legal step that starts at an earlier stage leaves the case where it is.
        $this->assertSame(Debt::STAGE_EXTRAJUDICIAL, $this->service->reachStage($debt, Debt::STAGE_SERASA, $actor, 'x')->stage);
        // Skipping ahead is allowed (not every case goes through every stage).
        $debt = $this->service->reachStage($debt, Debt::STAGE_JUDICIAL, $actor, 'Análise judicial aberta.');
        $this->assertSame(Debt::STAGE_JUDICIAL, $debt->stage);

        $this->assertRefused(fn () => $this->service->advance($debt, 'Mais uma', $actor), 'última etapa');
    }

    public function test_suspension_pauses_everything_until_resumed(): void
    {
        $collector = User::factory()->create();
        $debt = $this->createDebt(['stage' => Debt::STAGE_COLLECTION]);

        $debt = $this->service->suspend($debt, 'disputed', 'Responsável contesta a mensalidade de março.', $collector);
        $this->assertSame([Debt::SITUATION_SUSPENDED, 'disputed'], [$debt->situation, $debt->suspension_reason]);

        $this->assertRefused(fn () => $this->service->logAction($debt, ['channel' => CollectionAction::CHANNEL_WHATSAPP, 'outcome' => 'contacted'], $collector), 'Cobrança suspensa');
        $this->assertRefused(fn () => $this->service->advance($debt, 'Sem solução', $collector), 'Cobrança suspensa');
        $this->assertRefused(fn () => $this->service->suspend($debt, 'other', null, $collector), 'Cobrança suspensa');

        // Internal notes stay allowed while investigating.
        $note = $this->service->logAction($debt, ['channel' => CollectionAction::CHANNEL_INTERNAL_NOTE, 'outcome' => 'note', 'notes' => 'Pedir contrato à escola.'], $collector);
        $this->assertTrue($note->is_internal);

        $this->assertRefused(fn () => $this->service->resume($debt, '', $collector), 'resultado da conferência');
        $debt = $this->service->resume($debt, 'Escola confirmou o débito.', $collector);
        $this->assertSame([Debt::SITUATION_OPEN, null], [$debt->situation, $debt->suspension_reason]);
    }

    public function test_logging_disputed_or_reported_paid_outcome_suspends_the_case(): void
    {
        $collector = User::factory()->create();

        foreach (['disputed', 'reported_paid'] as $outcome) {
            $debt = $this->createDebt(['stage' => Debt::STAGE_COLLECTION]);
            $this->service->logAction($debt, ['channel' => CollectionAction::CHANNEL_PHONE, 'outcome' => $outcome], $collector);

            $this->assertSame([Debt::SITUATION_SUSPENDED, $outcome], [$debt->refresh()->situation, $debt->suspension_reason]);
        }
    }

    public function test_outbound_contact_is_blocked_during_conferencia(): void
    {
        $this->assertRefused(fn () => $this->service->logAction($this->createDebt(), ['channel' => CollectionAction::CHANNEL_WHATSAPP, 'outcome' => 'contacted'], User::factory()->create()), 'Confira a dívida');
    }

    public function test_closing_needs_a_reason_and_only_payments_settle_or_reopen(): void
    {
        $actor = User::factory()->create();
        $debt = $this->createDebt(['stage' => Debt::STAGE_COLLECTION]);

        $this->assertRefused(fn () => $this->service->reopenAfterReversal($debt), 'Somente dívidas quitadas');
        $debt = $this->service->settle($debt, 'Pago.');
        $this->assertSame(Debt::SITUATION_SETTLED, $debt->situation);
        $this->assertRefused(fn () => $this->service->close($debt, 'x', $actor), 'já está encerrada');
        $this->assertSame(Debt::SITUATION_OPEN, $this->service->reopenAfterReversal($debt, 'Estorno.')->situation);

        $this->assertRefused(fn () => $this->service->close($debt, '', $actor), 'motivo do encerramento');
        $this->assertSame(Debt::SITUATION_CLOSED, $this->service->close($debt, 'Escola retirou a dívida.', $actor)->situation);
        $this->assertRefused(fn () => $this->service->verify($debt, $actor), 'encerrada');
    }

    private function assertRefused(callable $call, string $message): void
    {
        try {
            $call();
        } catch (DomainException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }

        $this->fail("Expected refusal: {$message}");
    }

    public function test_assigning_collector_closes_previous_assignment_and_db_prevents_two_active_assignments(): void
    {
        $manager = User::factory()->create();
        $collectorA = User::factory()->create();
        $collectorB = User::factory()->create();
        $debt = $this->createDebt(['stage' => Debt::STAGE_COLLECTION]);

        $first = $this->service->assignCollector($debt, $collectorA, $manager, 'Primeira atribuição');
        $this->assertTrue($first->isActive());

        $second = $this->service->assignCollector($debt, $collectorB, $manager, 'Redistribuição');
        $first->refresh();

        $this->assertFalse($first->isActive());
        $this->assertSame('reassigned', $first->end_reason);
        $this->assertTrue($second->isActive());
        $this->assertSame($collectorB->id, $debt->activeAssignment()->value('collector_id'));

        // Direct duplicate active assignment must be rejected by SQLite partial unique index.
        $this->expectException(QueryException::class);
        DebtAssignment::create([
            'debt_id' => $debt->id,
            'collector_id' => $collectorA->id,
            'assigned_by' => $manager->id,
            'assigned_at' => now(),
            'ended_at' => null,
        ]);
    }
}
