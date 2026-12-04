<?php

namespace App\Services;

use App\Models\CollectionAction;
use App\Models\CollectionTask;
use App\Models\Debt;
use App\Models\DebtAssignment;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The case on the flowchart line: its stage (etapa) and situation (situação),
 * plus the collector's daily work (assignment, contacts, tasks).
 *
 * - Stage only moves forward: conferência -> cobrança -> Serasa ->
 *   extrajudicial -> judicial. Skipping is allowed (not every case goes
 *   through every stage); going back is not.
 * - Situation says whether the case is moving: open, suspended (disputed or
 *   payment reported, waiting for the check with the school), settled
 *   (only by confirmed payments) or closed (written off without payment).
 * - Negotiation is not a stage: it can happen at any stage (Debt::negotiationState).
 * Every change is audited.
 */
class DebtLifecycleService
{
    /** Conferência done: the case can be worked. */
    public function verify(Debt $debt, ?User $actor = null, ?string $notes = null): Debt
    {
        $this->assertOpen($debt);

        if ($debt->stage !== Debt::STAGE_VERIFICATION) {
            throw new DomainException('Esta dívida já foi conferida.');
        }

        return $this->changeStage($debt, Debt::STAGE_COLLECTION, $actor, $notes ?? 'Conferida e liberada para cobrança.');
    }

    /** "Sem solução": send the case to the next stage of the line. */
    public function advance(Debt $debt, string $reason, ?User $actor = null): Debt
    {
        $this->assertOpen($debt);
        $this->assertReason($reason, 'Informe por que o caso segue para a próxima etapa.');

        if ($debt->stage === Debt::STAGE_VERIFICATION) {
            throw new DomainException('Confira a dívida antes de avançar a etapa.');
        }

        $next = $debt->nextStage() ?? throw new DomainException('O caso já está na última etapa.');

        return $this->changeStage($debt, $next, $actor, $reason);
    }

    /**
     * Bring the stage up to $stage when a legal step starts there (e.g. a notice
     * drafted while the case is still in Serasa). Never moves backwards.
     */
    public function reachStage(Debt $debt, string $stage, User $actor, string $reason): Debt
    {
        if (Debt::stageIndex($stage) <= Debt::stageIndex($debt->stage)) {
            return $debt;
        }

        return $this->changeStage($debt, $stage, $actor, $reason);
    }

    /** Pause the case for a check with the school (dispute, payment reported) or another reason. */
    public function suspend(Debt $debt, string $reason, ?string $notes = null, ?User $actor = null): Debt
    {
        if (! array_key_exists($reason, Debt::SUSPENSION_REASONS)) {
            throw new InvalidArgumentException("Motivo de suspensão inválido: {$reason}.");
        }
        $this->assertOpen($debt);

        return $this->changeSituation($debt, Debt::SITUATION_SUSPENDED, $actor, $notes, $reason);
    }

    public function resume(Debt $debt, string $notes, ?User $actor = null): Debt
    {
        if (! $debt->isSuspended()) {
            throw new DomainException('Esta dívida não está suspensa.');
        }
        $this->assertReason($notes, 'Informe o resultado da conferência para retomar.');

        return $this->changeSituation($debt, Debt::SITUATION_OPEN, $actor, $notes);
    }

    /** Baixa without payment (e.g. school withdrew it, uncollectable). Settling is only by payments. */
    public function close(Debt $debt, string $reason, ?User $actor = null): Debt
    {
        if ($debt->isFinished()) {
            throw new DomainException('Esta dívida já está encerrada.');
        }
        $this->assertReason($reason, 'Informe o motivo do encerramento.');

        return $this->changeSituation($debt, Debt::SITUATION_CLOSED, $actor, $reason);
    }

    /** Called by PaymentAllocator when confirmed money covers everything owed. */
    public function settle(Debt $debt, string $reason): Debt
    {
        if ($debt->isFinished()) {
            return $debt;
        }

        return $this->changeSituation($debt, Debt::SITUATION_SETTLED, null, $reason);
    }

    /**
     * Reopen a settled debt because a confirmed payment was refunded. Only
     * money leaving can undo a settlement, never a manual change.
     */
    public function reopenAfterReversal(Debt $debt, ?string $reason = null): Debt
    {
        if ($debt->situation !== Debt::SITUATION_SETTLED) {
            throw new DomainException('Somente dívidas quitadas podem ser reabertas por estorno.');
        }

        return $this->changeSituation($debt, Debt::SITUATION_OPEN, null, $reason);
    }

    /**
     * Assign a collector to a debt, closing any existing active assignment in
     * the same transaction so the single-active-assignment invariant holds
     * across SQLite, PostgreSQL, and MySQL alike.
     */
    public function assignCollector(
        Debt $debt,
        User $collector,
        ?User $assignedBy = null,
        ?string $notes = null,
        string $endPreviousReason = 'reassigned',
    ): DebtAssignment {
        return DB::transaction(function () use (
            $debt,
            $collector,
            $assignedBy,
            $notes,
            $endPreviousReason,
        ): DebtAssignment {
            $now = now();

            // Close any currently open assignment inside the lock before inserting the new one.
            $debt->assignments()
                ->active()
                ->lockForUpdate()
                ->get()
                ->each(function (DebtAssignment $existing) use ($now, $endPreviousReason): void {
                    $existing->update([
                        'ended_at' => $now,
                        'end_reason' => $endPreviousReason,
                    ]);
                });

            $assignment = $debt->assignments()->create([
                'collector_id' => $collector->getKey(),
                'assigned_by' => $assignedBy?->getKey() ?? Auth::id(),
                'assigned_at' => $now,
                'notes' => $notes,
            ]);

            AuditLogger::log(
                event: 'debt_assigned',
                auditable: $assignment,
                newValues: [
                    'debt_id' => $debt->getKey(),
                    'collector_id' => $collector->getKey(),
                    'assigned_by' => $assignment->assigned_by,
                ],
            );

            return $assignment;
        });
    }

    public function endAssignment(
        Debt $debt,
        ?string $reason = null,
        ?User $actor = null,
    ): ?DebtAssignment {
        return DB::transaction(function () use ($debt, $reason, $actor): ?DebtAssignment {
            $active = $debt->assignments()->active()->lockForUpdate()->first();

            if (! $active) {
                return null;
            }

            $active->update([
                'ended_at' => now(),
                'end_reason' => $reason ?? 'ended',
            ]);

            AuditLogger::log(
                event: 'debt_assignment_ended',
                auditable: $active,
                newValues: [
                    'ended_at' => $active->ended_at?->toIso8601String(),
                    'end_reason' => $active->end_reason,
                ],
                metadata: array_filter([
                    'actor_id' => $actor?->getKey() ?? Auth::id(),
                ]),
            );

            return $active;
        });
    }

    /**
     * Record a collection touchpoint or internal note.
     *
     * Outbound contacts need an open case past conferência. Internal notes
     * are always allowed (investigation) and never shown to the school.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function logAction(
        Debt $debt,
        array $attributes,
        ?User $actor = null,
    ): CollectionAction {
        $channel = (string) ($attributes['channel'] ?? CollectionAction::CHANNEL_PHONE);
        $outcome = (string) ($attributes['outcome'] ?? 'contacted');
        $isInternal = (bool) ($attributes['is_internal'] ?? false)
            || $channel === CollectionAction::CHANNEL_INTERNAL_NOTE;

        $isOutboundContact = ! $isInternal && $channel !== CollectionAction::CHANNEL_SYSTEM;

        if ($isOutboundContact) {
            $this->assertOpen($debt);

            if ($debt->stage === Debt::STAGE_VERIFICATION) {
                throw new DomainException('Confira a dívida antes de registrar contatos de cobrança.');
            }
        }

        return DB::transaction(function () use ($debt, $attributes, $actor, $channel, $outcome, $isInternal): CollectionAction {
            $activeAssignmentId = $attributes['debt_assignment_id']
                ?? $debt->activeAssignment()->value('id');

            $action = $debt->collectionActions()->create([
                'debt_assignment_id' => $activeAssignmentId,
                'user_id' => $actor?->getKey() ?? Auth::id(),
                'channel' => $channel,
                'outcome' => $outcome,
                'acted_at' => $attributes['acted_at'] ?? now(),
                'notes' => $attributes['notes'] ?? null,
                'is_internal' => $isInternal,
                'evidence_path' => $attributes['evidence_path'] ?? null,
                'evidence_original_name' => $attributes['evidence_original_name'] ?? null,
            ]);

            // Flowchart: a dispute or a reported payment suspends collection for a check with the school.
            if ($debt->isOpen() && in_array($outcome, ['disputed', 'reported_paid'], true)) {
                $this->suspend($debt, $outcome, $outcome === 'disputed' ? 'Contestação registrada durante atendimento.' : 'Pagamento informado pelo responsável.', $actor);
            }

            return $action;
        });
    }

    public function scheduleTask(
        Debt $debt,
        User $assignee,
        string $title,
        CarbonInterface $dueAt,
        ?string $description = null,
        string $priority = 'normal',
        ?CollectionAction $sourceAction = null,
        ?User $creator = null,
    ): CollectionTask {
        return $debt->collectionTasks()->create([
            'assigned_to' => $assignee->getKey(),
            'created_by' => $creator?->getKey() ?? Auth::id(),
            'collection_action_id' => $sourceAction?->getKey(),
            'title' => $title,
            'description' => $description,
            'due_at' => $dueAt,
            'status' => CollectionTask::STATUS_PENDING,
            'priority' => $priority,
        ]);
    }

    public function completeTask(CollectionTask $task, ?User $actor = null): CollectionTask
    {
        $task->update([
            'status' => CollectionTask::STATUS_COMPLETED,
            'completed_at' => now(),
            'completed_by' => $actor?->getKey() ?? Auth::id(),
        ]);

        return $task->refresh();
    }

    private function changeStage(Debt $debt, string $stage, ?User $actor, ?string $reason): Debt
    {
        return DB::transaction(function () use ($debt, $stage, $actor, $reason): Debt {
            $old = $debt->stage;
            $debt->update(['stage' => $stage]);

            AuditLogger::log(event: 'debt_stage_changed', auditable: $debt,
                oldValues: ['stage' => $old], newValues: ['stage' => $stage],
                metadata: array_filter(['actor_id' => $actor?->getKey() ?? Auth::id(), 'reason' => $reason]));

            return $debt->refresh();
        });
    }

    private function changeSituation(Debt $debt, string $situation, ?User $actor, ?string $notes, ?string $suspensionReason = null): Debt
    {
        return DB::transaction(function () use ($debt, $situation, $actor, $notes, $suspensionReason): Debt {
            $old = $debt->situation;
            $debt->update(['situation' => $situation, 'suspension_reason' => $suspensionReason, 'situation_notes' => $notes]);

            AuditLogger::log(event: 'debt_situation_changed', auditable: $debt,
                oldValues: ['situation' => $old], newValues: array_filter(['situation' => $situation, 'suspension_reason' => $suspensionReason]),
                metadata: array_filter(['actor_id' => $actor?->getKey() ?? Auth::id(), 'reason' => $notes]));

            return $debt->refresh();
        });
    }

    private function assertOpen(Debt $debt): void
    {
        if ($debt->isOpen()) {
            return;
        }

        throw new DomainException(match ($debt->situation) {
            Debt::SITUATION_SUSPENDED => 'Cobrança suspensa ('.mb_strtolower(Debt::SUSPENSION_REASONS[$debt->suspension_reason] ?? 'motivo não informado').'). Retome o caso antes de prosseguir.',
            default => 'Esta dívida está encerrada.',
        });
    }

    private function assertReason(?string $text, string $message): void
    {
        if (blank($text)) {
            throw new DomainException($message);
        }
    }
}
