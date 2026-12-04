<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\ExtrajudicialNotice;
use App\Models\JudicialCase;
use App\Models\JudicialCaseEvent;
use App\Models\SerasaRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9: Serasa, extrajudicial notices and judicial cases.
 *
 * Rules enforced here (the UI only calls these methods):
 * - Only legal-team roles operate; approvals need an approver role and a
 *   different person from the requester (separation of duties).
 * - No escalation step on a case that is finished, suspended (dispute or
 *   payment under check: "a contested debt is not pursued without
 *   investigation") or not yet past conferência.
 * - Starting a step brings the case's stage up to it (never back):
 *   Serasa request/skip -> serasa, notice -> extrajudicial, review -> judicial.
 * - Judicial review and court filing are separate stages.
 * - Every transition is audited.
 *
 * Deliberately NOT decided here (open legal terms, §3.4): notice wording,
 * response-deadline length, Serasa/court integrations. Those are entered
 * by the user or uploaded as documents.
 */
class LegalEscalationService
{
    public function __construct(private readonly DebtLifecycleService $lifecycle) {}

    // ---- Serasa -------------------------------------------------------

    public function requestSerasa(Debt $debt, string $analysisNotes, User $actor, ?string $evidencePath = null, ?string $evidenceName = null): SerasaRecord
    {
        $this->assertLegal($actor);
        $this->assertPursuable($debt);
        $this->assertRequired($analysisNotes, 'Descreva a análise que fundamenta a negativação.');

        if ($debt->serasaRecords()->open()->exists()) {
            throw new DomainException('Já existe um registro Serasa em aberto para esta dívida.');
        }

        $this->lifecycle->reachStage($debt, Debt::STAGE_SERASA, $actor, 'Análise de negativação solicitada.');

        return $this->persist(SerasaRecord::create([
            'debt_id' => $debt->getKey(),
            'status' => SerasaRecord::STATUS_PENDING_REVIEW,
            'analysis_notes' => $analysisNotes,
            'evidence_path' => $evidencePath,
            'evidence_original_name' => $evidenceName,
            'requested_by' => $actor->getKey(),
        ]), 'serasa_requested', $actor, [], ['status' => SerasaRecord::STATUS_PENDING_REVIEW]);
    }

    /** Documented decision not to negativate (e.g. small amount, ongoing talks). */
    public function skipSerasa(Debt $debt, string $justification, User $actor): SerasaRecord
    {
        $this->assertLegal($actor);
        $this->assertPursuable($debt);
        $this->assertRequired($justification, 'Informe a justificativa para não negativar.');

        if ($debt->serasaRecords()->open()->exists()) {
            throw new DomainException('Já existe um registro Serasa em aberto para esta dívida.');
        }

        $this->lifecycle->reachStage($debt, Debt::STAGE_SERASA, $actor, 'Serasa avaliada e dispensada.');

        return $this->persist(SerasaRecord::create([
            'debt_id' => $debt->getKey(),
            'status' => SerasaRecord::STATUS_SKIPPED,
            'skip_justification' => $justification,
            'requested_by' => $actor->getKey(),
        ]), 'serasa_skipped', $actor, [], ['status' => SerasaRecord::STATUS_SKIPPED], ['justification' => $justification]);
    }

    public function decideSerasa(SerasaRecord $record, bool $approve, User $approver, ?string $notes = null): SerasaRecord
    {
        $this->assertStatus($record->status, [SerasaRecord::STATUS_PENDING_REVIEW], 'Este registro não está aguardando análise.');
        $this->assertApprover($approver, (int) $record->requested_by, 'Quem solicitou a negativação não pode aprová-la (segregação de funções).');

        if (! $approve) {
            $this->assertRequired($notes, 'Informe o motivo da rejeição.');
        }

        $status = $approve ? SerasaRecord::STATUS_APPROVED : SerasaRecord::STATUS_REJECTED;

        return $this->transition($record, [
            'status' => $status,
            'decided_by' => $approver->getKey(),
            'decided_at' => now(),
            'decision_notes' => $notes,
        ], $approve ? 'serasa_approved' : 'serasa_rejected', $approver);
    }

    public function includeSerasa(SerasaRecord $record, CarbonImmutable $includedOn, User $actor): SerasaRecord
    {
        $this->assertLegal($actor);
        $this->assertStatus($record->status, [SerasaRecord::STATUS_APPROVED], 'Somente negativações aprovadas podem ser registradas como incluídas.');
        // The debt may have changed since approval (payment, dispute).
        $this->assertPursuable($record->debt);
        $this->assertNotFuture($includedOn, 'A data de inclusão não pode estar no futuro.');

        return $this->transition($record, [
            'status' => SerasaRecord::STATUS_INCLUDED,
            'included_on' => $includedOn->toDateString(),
            'included_by' => $actor->getKey(),
        ], 'serasa_included', $actor);
    }

    public function excludeSerasa(SerasaRecord $record, CarbonImmutable $excludedOn, string $reason, User $actor): SerasaRecord
    {
        $this->assertLegal($actor);
        $this->assertStatus($record->status, [SerasaRecord::STATUS_INCLUDED], 'Somente registros negativados podem ser excluídos.');
        $this->assertRequired($reason, 'Informe o motivo da exclusão.');
        $this->assertNotFuture($excludedOn, 'A data de exclusão não pode estar no futuro.');

        if ($excludedOn->lessThan(CarbonImmutable::parse($record->included_on))) {
            throw new DomainException('A exclusão não pode ser anterior à inclusão.');
        }

        return $this->transition($record, [
            'status' => SerasaRecord::STATUS_EXCLUDED,
            'excluded_on' => $excludedOn->toDateString(),
            'exclusion_reason' => $reason,
        ], 'serasa_excluded', $actor);
    }

    // ---- Extrajudicial notices ---------------------------------------

    /** @param array<string, bool> $checklist */
    public function draftNotice(Debt $debt, array $checklist, User $actor, ?string $notes = null): ExtrajudicialNotice
    {
        $this->assertLegal($actor);

        $this->assertPursuable($debt);
        $this->lifecycle->reachStage($debt, Debt::STAGE_EXTRAJUDICIAL, $actor, 'Notificação extrajudicial em preparo.');

        return $this->persist(ExtrajudicialNotice::create([
            'debt_id' => $debt->getKey(),
            'status' => ExtrajudicialNotice::STATUS_DRAFT,
            'document_checklist' => $this->normalizeChecklist($checklist),
            'notes' => $notes,
            'created_by' => $actor->getKey(),
        ]), 'notice_drafted', $actor, [], ['status' => ExtrajudicialNotice::STATUS_DRAFT]);
    }

    /** @param array<string, bool> $checklist */
    public function updateNoticeChecklist(ExtrajudicialNotice $notice, array $checklist, User $actor): ExtrajudicialNotice
    {
        $this->assertLegal($actor);
        $this->assertStatus($notice->status, [ExtrajudicialNotice::STATUS_DRAFT], 'Somente rascunhos podem ter o checklist alterado.');

        return $this->transition($notice, ['document_checklist' => $this->normalizeChecklist($checklist)], 'notice_checklist_updated', $actor);
    }

    /**
     * @param  array{notice_path: ?string, notice_original_name?: ?string, delivery_method: ?string, tracking_code?: ?string, sent_on: string, response_deadline: string}  $data
     */
    public function sendNotice(ExtrajudicialNotice $notice, array $data, User $actor): ExtrajudicialNotice
    {
        $this->assertLegal($actor);
        $this->assertStatus($notice->status, [ExtrajudicialNotice::STATUS_DRAFT], 'Somente rascunhos podem ser enviados.');
        $this->assertPursuable($notice->debt);

        if ($missing = $notice->missingDocuments()) {
            throw new DomainException('Documentos pendentes no checklist: '.implode('; ', $missing).'.');
        }
        $this->assertRequired($data['notice_path'] ?? null, 'Anexe a notificação enviada.');

        if (! array_key_exists((string) ($data['delivery_method'] ?? ''), config('legal.delivery_methods'))) {
            throw new DomainException('Informe um meio de envio válido.');
        }

        $sentOn = CarbonImmutable::parse($data['sent_on']);
        $deadline = CarbonImmutable::parse($data['response_deadline']);
        $this->assertNotFuture($sentOn, 'A data de envio não pode estar no futuro.');

        if ($deadline->lessThanOrEqualTo($sentOn)) {
            throw new DomainException('O prazo de resposta deve ser posterior ao envio.');
        }

        return $this->transition($notice, [
            'status' => ExtrajudicialNotice::STATUS_SENT,
            'notice_path' => $data['notice_path'],
            'notice_original_name' => $data['notice_original_name'] ?? null,
            'delivery_method' => $data['delivery_method'],
            'tracking_code' => $data['tracking_code'] ?? null,
            'sent_on' => $sentOn->toDateString(),
            'response_deadline' => $deadline->toDateString(),
        ], 'notice_sent', $actor);
    }

    public function markNoticeDelivered(ExtrajudicialNotice $notice, CarbonImmutable $deliveredOn, User $actor): ExtrajudicialNotice
    {
        $this->assertLegal($actor);
        $this->assertStatus($notice->status, [ExtrajudicialNotice::STATUS_SENT], 'Somente notificações enviadas podem ser marcadas como entregues.');
        $this->assertNotFuture($deliveredOn, 'A data de entrega não pode estar no futuro.');

        if ($deliveredOn->lessThan(CarbonImmutable::parse($notice->sent_on))) {
            throw new DomainException('A entrega não pode ser anterior ao envio.');
        }

        return $this->transition($notice, [
            'status' => ExtrajudicialNotice::STATUS_DELIVERED,
            'delivered_on' => $deliveredOn->toDateString(),
        ], 'notice_delivered', $actor);
    }

    public function markNoticeReturned(ExtrajudicialNotice $notice, string $reason, User $actor): ExtrajudicialNotice
    {
        $this->assertLegal($actor);
        $this->assertStatus($notice->status, [ExtrajudicialNotice::STATUS_SENT], 'Somente notificações enviadas podem ser devolvidas.');
        $this->assertRequired($reason, 'Informe o motivo da devolução.');

        return $this->transition($notice, [
            'status' => ExtrajudicialNotice::STATUS_RETURNED,
            'notes' => trim(($notice->notes ? $notice->notes."\n" : '').'Devolvida: '.$reason),
        ], 'notice_returned', $actor);
    }

    public function registerNoticeResponse(ExtrajudicialNotice $notice, CarbonImmutable $respondedOn, string $responseNotes, User $actor): ExtrajudicialNotice
    {
        $this->assertLegal($actor);
        $this->assertStatus($notice->status, ExtrajudicialNotice::AWAITING_RESPONSE, 'Esta notificação não está aguardando resposta.');
        $this->assertRequired($responseNotes, 'Descreva a resposta recebida.');
        $this->assertNotFuture($respondedOn, 'A data da resposta não pode estar no futuro.');

        return $this->transition($notice, [
            'status' => ExtrajudicialNotice::STATUS_RESPONDED,
            'responded_on' => $respondedOn->toDateString(),
            'response_notes' => $responseNotes,
        ], 'notice_responded', $actor);
    }

    public function cancelNotice(ExtrajudicialNotice $notice, string $reason, User $actor): ExtrajudicialNotice
    {
        $this->assertLegal($actor);
        $this->assertStatus($notice->status, [ExtrajudicialNotice::STATUS_DRAFT], 'Somente rascunhos podem ser cancelados; notificações enviadas ficam no histórico.');
        $this->assertRequired($reason, 'Informe o motivo do cancelamento.');

        return $this->transition($notice, [
            'status' => ExtrajudicialNotice::STATUS_CANCELLED,
            'notes' => trim(($notice->notes ? $notice->notes."\n" : '').'Cancelada: '.$reason),
        ], 'notice_cancelled', $actor);
    }

    // ---- Judicial ----------------------------------------------------

    public function openJudicialReview(Debt $debt, string $reviewNotes, User $actor): JudicialCase
    {
        $this->assertLegal($actor);
        $this->assertPursuable($debt);
        $this->assertRequired($reviewNotes, 'Descreva os fundamentos para a análise judicial.');

        if ($debt->judicialCases()->open()->exists()) {
            throw new DomainException('Já existe um caso judicial em aberto para esta dívida.');
        }

        $this->lifecycle->reachStage($debt, Debt::STAGE_JUDICIAL, $actor, 'Análise judicial aberta.');

        return $this->persist(JudicialCase::create([
            'debt_id' => $debt->getKey(),
            'stage' => JudicialCase::STAGE_REVIEW,
            'review_notes' => $reviewNotes,
            'requested_by' => $actor->getKey(),
        ]), 'judicial_review_opened', $actor, [], ['stage' => JudicialCase::STAGE_REVIEW]);
    }

    /** Decide the review: approve the filing, or record the decision not to file. */
    public function decideJudicialReview(JudicialCase $case, bool $file, string $notes, User $approver): JudicialCase
    {
        $this->assertStatus($case->stage, [JudicialCase::STAGE_REVIEW], 'Este caso não está em análise judicial.');
        $this->assertApprover($approver, (int) $case->requested_by, 'Quem solicitou a análise não pode decidi-la (segregação de funções).');
        $this->assertRequired($notes, 'Registre a fundamentação da decisão.');

        return $this->transition($case, [
            'stage' => $file ? JudicialCase::STAGE_FILING_APPROVED : JudicialCase::STAGE_NOT_FILED,
            'reviewed_by' => $approver->getKey(),
            'reviewed_at' => now(),
            'review_decision_notes' => $notes,
        ], $file ? 'judicial_filing_approved' : 'judicial_not_filed', $approver);
    }

    /** @param array{lawyer_name: ?string, lawyer_oab?: ?string, court: ?string, case_number: ?string, filed_on: string} $data */
    public function registerFiling(JudicialCase $case, array $data, User $actor): JudicialCase
    {
        $this->assertLegal($actor);
        $this->assertStatus($case->stage, [JudicialCase::STAGE_FILING_APPROVED], 'O ajuizamento precisa ser aprovado antes de ser registrado.');
        $this->assertPursuable($case->debt);

        foreach (['lawyer_name' => 'advogado', 'court' => 'vara/tribunal', 'case_number' => 'número do processo'] as $field => $label) {
            $this->assertRequired($data[$field] ?? null, "Informe o {$label}.");
        }

        $filedOn = CarbonImmutable::parse($data['filed_on']);
        $this->assertNotFuture($filedOn, 'A data do ajuizamento não pode estar no futuro.');

        return $this->transition($case, [
            'stage' => JudicialCase::STAGE_FILED,
            'lawyer_name' => $data['lawyer_name'],
            'lawyer_oab' => $data['lawyer_oab'] ?? null,
            'court' => $data['court'],
            'case_number' => $data['case_number'],
            'filed_on' => $filedOn->toDateString(),
        ], 'judicial_filed', $actor);
    }

    /** Close a filed case (judgment, settlement...) or an approved filing that was abandoned. */
    public function closeJudicialCase(JudicialCase $case, string $outcome, CarbonImmutable $closedOn, User $actor, ?string $notes = null): JudicialCase
    {
        $this->assertLegal($actor);
        $this->assertStatus($case->stage, [JudicialCase::STAGE_FILED, JudicialCase::STAGE_FILING_APPROVED], 'Somente casos aprovados ou ajuizados podem ser encerrados.');
        $this->assertRequired($outcome, 'Informe o desfecho do caso.');
        $this->assertNotFuture($closedOn, 'A data de encerramento não pode estar no futuro.');

        return $this->transition($case, [
            'stage' => JudicialCase::STAGE_CLOSED,
            'outcome' => $outcome,
            'closed_on' => $closedOn->toDateString(),
            'closure_notes' => $notes,
        ], 'judicial_closed', $actor);
    }

    /** @param array{type: string, title: string, occurs_at: string, amount_cents?: ?int, notes?: ?string} $data */
    public function addCaseEvent(JudicialCase $case, array $data, User $actor): JudicialCaseEvent
    {
        $this->assertLegal($actor);
        $this->assertStatus($case->stage, [JudicialCase::STAGE_FILING_APPROVED, JudicialCase::STAGE_FILED], 'Prazos, audiências e despesas só podem ser lançados em casos aprovados ou ajuizados.');

        if (! array_key_exists($data['type'] ?? '', JudicialCaseEvent::TYPES)) {
            throw new DomainException('Tipo de evento inválido.');
        }
        $this->assertRequired($data['title'] ?? null, 'Informe a descrição do evento.');

        $isExpense = $data['type'] === JudicialCaseEvent::TYPE_EXPENSE;
        $amount = $data['amount_cents'] ?? null;

        if ($isExpense && (! is_int($amount) || $amount <= 0)) {
            throw new DomainException('Informe o valor da despesa.');
        }

        $event = $case->events()->create([
            'type' => $data['type'],
            'title' => $data['title'],
            'occurs_at' => CarbonImmutable::parse($data['occurs_at']),
            'amount_cents' => $isExpense ? $amount : null,
            'notes' => $data['notes'] ?? null,
            // Expenses and movements are facts already done; only deadlines/hearings stay pending.
            'completed_at' => in_array($data['type'], JudicialCaseEvent::SCHEDULED_TYPES, true) ? null : now(),
            'created_by' => $actor->getKey(),
        ]);

        AuditLogger::log(event: 'judicial_event_added', auditable: $case, newValues: $event->only(['type', 'title', 'occurs_at', 'amount_cents']), metadata: ['actor_id' => $actor->getKey()]);

        return $event;
    }

    public function completeCaseEvent(JudicialCaseEvent $event, User $actor): JudicialCaseEvent
    {
        $this->assertLegal($actor);

        if (! in_array($event->type, JudicialCaseEvent::SCHEDULED_TYPES, true) || $event->completed_at !== null) {
            throw new DomainException('Este evento não está pendente.');
        }

        return $this->transition($event, ['completed_at' => now()], 'judicial_event_completed', $actor);
    }

    // ---- Legal Workspace ---------------------------------------------

    /**
     * @return array{serasa_reviews: Collection<int, SerasaRecord>, judicial_reviews: Collection<int, JudicialCase>, notice_deadlines: Collection<int, ExtrajudicialNotice>, case_deadlines: Collection<int, JudicialCaseEvent>, approved_serasa: Collection<int, SerasaRecord>, approved_filings: Collection<int, JudicialCase>}
     */
    public function workspace(CarbonImmutable $today): array
    {
        $until = $today->addDays((int) config('legal.deadline_window_days'));

        return [
            'serasa_reviews' => SerasaRecord::with(['debt.school', 'debt.guardian', 'requester'])->where('status', SerasaRecord::STATUS_PENDING_REVIEW)->oldest()->get(),
            'judicial_reviews' => JudicialCase::with(['debt.school', 'debt.guardian', 'requester'])->where('stage', JudicialCase::STAGE_REVIEW)->oldest()->get(),
            // Approved but not yet acted on: next step belongs to the legal team.
            'approved_serasa' => SerasaRecord::with(['debt.school', 'debt.guardian'])->where('status', SerasaRecord::STATUS_APPROVED)->oldest('decided_at')->get(),
            'approved_filings' => JudicialCase::with(['debt.school', 'debt.guardian'])->where('stage', JudicialCase::STAGE_FILING_APPROVED)->oldest('reviewed_at')->get(),
            'notice_deadlines' => ExtrajudicialNotice::with(['debt.school', 'debt.guardian'])->awaitingResponse()
                ->whereDate('response_deadline', '<=', $until->toDateString())->orderBy('response_deadline')->get(),
            'case_deadlines' => JudicialCaseEvent::with(['judicialCase.debt.school', 'judicialCase.debt.guardian'])
                ->pendingUntil($until->endOfDay())->orderBy('occurs_at')->get(),
        ];
    }

    public static function isLegalUser(?User $user): bool
    {
        return $user instanceof User && ! $user->isSchoolScoped() && $user->hasAnyRole(config('legal.roles'));
    }

    public static function isApprover(?User $user): bool
    {
        return $user instanceof User && ! $user->isSchoolScoped() && $user->hasAnyRole(config('legal.approver_roles'));
    }

    // ---- Guards / helpers --------------------------------------------

    private function assertLegal(User $user): void
    {
        if (! self::isLegalUser($user)) {
            throw new DomainException('Somente a equipe jurídica ou gestores podem operar casos jurídicos.');
        }
    }

    private function assertApprover(User $approver, int $requesterId, string $sameUserMessage): void
    {
        if (! self::isApprover($approver)) {
            throw new DomainException('Somente gestores podem aprovar esta etapa.');
        }

        if ($requesterId === (int) $approver->getKey()) {
            throw new DomainException($sameUserMessage);
        }
    }

    private function assertPursuable(Debt $debt): void
    {
        if ($debt->isFinished()) {
            throw new DomainException('Esta dívida está encerrada.');
        }

        if ($debt->isSuspended()) {
            throw new DomainException('Cobrança suspensa nesta dívida (contestação ou pagamento em conferência). Retome o caso antes de escalar.');
        }

        if ($debt->stage === Debt::STAGE_VERIFICATION) {
            throw new DomainException('Confira a dívida antes de escalar.');
        }
    }

    /** @param list<string> $allowed */
    private function assertStatus(string $current, array $allowed, string $message): void
    {
        if (! in_array($current, $allowed, true)) {
            throw new DomainException($message);
        }
    }

    private function assertRequired(?string $value, string $message): void
    {
        if (blank($value)) {
            throw new DomainException($message);
        }
    }

    private function assertNotFuture(CarbonImmutable $date, string $message): void
    {
        if ($date->startOfDay()->greaterThan(CarbonImmutable::today())) {
            throw new DomainException($message);
        }
    }

    /** Keep only known checklist keys, as booleans. @return array<string, bool> */
    private function normalizeChecklist(array $checklist): array
    {
        return collect(config('legal.notice_checklist'))
            ->mapWithKeys(fn (string $label, string $key): array => [$key => (bool) ($checklist[$key] ?? false)])
            ->all();
    }

    /** Audit a freshly created record. */
    private function persist(Model $model, string $event, User $actor, array $old, array $new, array $meta = []): Model
    {
        AuditLogger::log(event: $event, auditable: $model, oldValues: $old ?: null, newValues: $new, metadata: ['actor_id' => $actor->getKey(), 'debt_id' => $model->getAttribute('debt_id'), ...$meta]);

        return $model;
    }

    /** Apply an update atomically and audit old/new values of the changed fields. */
    private function transition(Model $model, array $changes, string $event, User $actor): Model
    {
        return DB::transaction(function () use ($model, $changes, $event, $actor): Model {
            $old = $model->only(array_keys($changes));
            $model->update($changes);
            AuditLogger::log(event: $event, auditable: $model, oldValues: $old, newValues: $changes, metadata: ['actor_id' => $actor->getKey()]);

            return $model->refresh();
        });
    }
}
