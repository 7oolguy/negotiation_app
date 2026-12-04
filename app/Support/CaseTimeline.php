<?php

namespace App\Support;

use App\Models\Agreement;
use App\Models\AuditLog;
use App\Models\CollectionAction;
use App\Models\Debt;
use App\Models\JudicialCase;
use App\Models\Payment;
use App\Models\SerasaRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything that happened on a case, newest first, in one list: contacts,
 * stage and situation changes, responsible changes, agreements, payments and
 * (for the legal team only) Serasa, notices and the judicial case. Read-only:
 * each item's own tab is where it is worked.
 */
class CaseTimeline
{
    /**
     * @return Collection<int, array{at: Carbon, kind: string, title: string, detail: ?string, by: ?string, internal: bool, url: ?string, seq: int}>
     */
    public static function for(Debt $debt, bool $withLegal): Collection
    {
        $items = collect();
        // seq keeps insertion order as the tie-breaker for events in the same second.
        $add = function (?Carbon $at, string $kind, string $title, ?string $detail = null, ?string $by = null, bool $internal = false, ?string $url = null) use ($items): void {
            if ($at !== null) {
                $seq = $items->count();
                $items->push(compact('at', 'kind', 'title', 'detail', 'by', 'internal', 'url', 'seq'));
            }
        };

        foreach ($debt->collectionActions()->with('user')->get() as $a) {
            $title = $a->channel === CollectionAction::CHANNEL_INTERNAL_NOTE
                ? 'Nota interna'
                : (CollectionAction::CHANNELS[$a->channel] ?? $a->channel).' · '.(CollectionAction::OUTCOMES[$a->outcome] ?? $a->outcome);
            $add($a->acted_at, 'contact', $title, $a->notes, $a->user?->name ?? 'Sistema', (bool) $a->is_internal,
                $a->evidence_path ? route('collection-actions.evidence', $a) : null);
        }

        // Stage and situation changes are recorded only in the audit log.
        $changes = AuditLog::with('user')->where('auditable_type', $debt->getMorphClass())->where('auditable_id', $debt->getKey())
            ->whereIn('event', ['debt_stage_changed', 'debt_situation_changed'])->get();
        // Service calls record who acted in metadata.actor_id (no session user in jobs/seeders).
        $actors = User::whereIn('id', $changes->pluck('metadata.actor_id')->filter()->unique())->pluck('name', 'id');
        foreach ($changes as $log) {
            $title = $log->event === 'debt_stage_changed'
                ? 'Etapa: '.(Debt::STAGES[$log->new_values['stage'] ?? ''] ?? '?')
                : match ($log->new_values['situation'] ?? null) {
                    Debt::SITUATION_SUSPENDED => 'Suspenso: '.mb_strtolower(Debt::SUSPENSION_REASONS[$log->new_values['suspension_reason'] ?? 'other'] ?? ''),
                    Debt::SITUATION_OPEN => ($log->old_values['situation'] ?? null) === Debt::SITUATION_SETTLED ? 'Reaberto' : 'Cobrança retomada',
                    Debt::SITUATION_SETTLED => 'Quitado',
                    Debt::SITUATION_CLOSED => 'Encerrado',
                    default => 'Situação alterada',
                };
            $add($log->created_at, 'stage', $title, $log->metadata['reason'] ?? null, $log->user?->name ?? $actors[$log->metadata['actor_id'] ?? 0] ?? 'Sistema');
        }

        foreach ($debt->assignments()->with(['collector', 'assignedBy'])->get() as $as) {
            $add($as->assigned_at, 'assignment', 'Responsável: '.($as->collector?->name ?? '—'), $as->notes, $as->assignedBy?->name);
        }

        foreach ($debt->agreements()->with('creator')->get() as $ag) {
            $kind = Agreement::KINDS[$ag->kind] ?? $ag->kind;
            $add($ag->created_at, 'agreement', "{$kind} proposto: ".Money::brl($ag->negotiated_total_cents), null, $ag->creator?->name);
            $add($ag->accepted_at, 'agreement', "{$kind} assinado");
            $add($ag->closed_at, 'agreement', "{$kind} encerrado: ".mb_strtolower(Agreement::STATUSES[$ag->status] ?? $ag->status), $ag->close_reason);
        }

        foreach ($debt->payments()->with(['reporter', 'reviewer'])->get() as $p) {
            $amount = Money::brl($p->amount_cents);
            $add($p->created_at, 'payment', "Pagamento registrado: {$amount} (recebido por ".mb_strtolower(Payment::RECEIVERS[$p->received_by] ?? $p->received_by).')', $p->notes, $p->reporter?->name);
            if ($p->reviewed_at) {
                $add($p->reviewed_at, 'payment', $p->status === Payment::STATUS_REJECTED ? "Pagamento recusado: {$amount}" : "Pagamento confirmado: {$amount}", $p->review_notes, $p->reviewer?->name);
            }
            $add($p->refunded_at, 'payment', "Pagamento estornado: {$amount}", $p->refund_reason);
        }

        if ($withLegal) {
            foreach ($debt->serasaRecords()->get() as $r) {
                $add($r->created_at, 'legal', $r->skip_justification ? 'Serasa: não negativar' : 'Serasa: negativação solicitada', $r->skip_justification ?? $r->analysis_notes, null, true);
                $add($r->decided_at, 'legal', 'Serasa: '.mb_strtolower(SerasaRecord::STATUSES[$r->status] ?? $r->status), $r->decision_notes, null, true);
            }
            foreach ($debt->extrajudicialNotices()->get() as $n) {
                $add($n->sent_on, 'legal', 'Notificação extrajudicial enviada', $n->tracking_code, null, true);
                $add($n->responded_on, 'legal', 'Notificação respondida', $n->response_notes, null, true);
            }
            foreach ($debt->judicialCases()->get() as $c) {
                $add($c->created_at, 'legal', 'Análise judicial aberta', $c->review_notes, null, true);
                $add($c->reviewed_at, 'legal', 'Análise judicial: '.mb_strtolower(JudicialCase::STAGES[$c->stage] ?? $c->stage), $c->review_decision_notes, null, true);
                $add($c->filed_on, 'legal', 'Ação ajuizada: '.$c->case_number, $c->court, null, true);
            }
        }

        return $items->sort(fn (array $a, array $b) => [$b['at']->getTimestamp(), $b['seq']] <=> [$a['at']->getTimestamp(), $a['seq']])->values();
    }
}
