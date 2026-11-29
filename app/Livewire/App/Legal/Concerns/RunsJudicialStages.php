<?php

namespace App\Livewire\App\Legal\Concerns;

use App\Models\JudicialCase;
use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;

/**
 * Stage actions of a judicial case (decide the review, register the filing,
 * close), shared by the debt's Judicial tab and the case page, as in
 * Filament. The host provides $form, attempt(), user() and judicialCase(),
 * which must scope the browser-sent id to what the host shows.
 * View: livewire.app.legal.partials.stage-{buttons,form}.
 */
trait RunsJudicialStages
{
    public string $stageNotes = '';

    public string $lawyerName = '';

    public string $lawyerOab = '';

    public string $court = '';

    public string $caseNumber = '';

    public string $stageDate = '';

    public string $outcome = '';

    abstract protected function judicialCase(int $id): JudicialCase;

    /** $file: approve the filing (true) or record the decision not to file (false). */
    public function decideReview(int $id, bool $file, LegalEscalationService $legal): void
    {
        $case = $this->judicialCase($id);
        $this->validate(['stageNotes' => ['required', 'string']], [], ['stageNotes' => 'fundamentação']);

        // Approver role and requester != approver are enforced by the service.
        $this->attempt(fn () => $legal->decideJudicialReview($case, $file, $this->stageNotes, $this->user()),
            $file ? 'Ajuizamento aprovado.' : 'Decisão registrada.', ['form', 'stageNotes']);
    }

    public function registerFiling(int $id, LegalEscalationService $legal): void
    {
        $case = $this->judicialCase($id);
        $this->validate([
            'lawyerName' => ['required', 'string', 'max:255'],
            'lawyerOab' => ['nullable', 'string', 'max:50'],
            'court' => ['required', 'string', 'max:255'],
            'caseNumber' => ['required', 'string', 'max:255'],
            'stageDate' => ['required', 'date'],
        ], [], ['lawyerName' => 'advogado', 'court' => 'vara/tribunal', 'caseNumber' => 'número do processo', 'stageDate' => 'data do ajuizamento']);

        $this->attempt(fn () => $legal->registerFiling($case, [
            'lawyer_name' => $this->lawyerName,
            'lawyer_oab' => $this->lawyerOab ?: null,
            'court' => $this->court,
            'case_number' => $this->caseNumber,
            'filed_on' => $this->stageDate,
        ], $this->user()), 'Ajuizamento registrado.', ['form', 'lawyerName', 'lawyerOab', 'court', 'caseNumber']);
    }

    public function closeCase(int $id, LegalEscalationService $legal): void
    {
        $case = $this->judicialCase($id);
        $this->validate(['outcome' => ['required', 'string', 'max:255'], 'stageDate' => ['required', 'date']], [], ['outcome' => 'desfecho', 'stageDate' => 'data de encerramento']);

        $this->attempt(fn () => $legal->closeJudicialCase($case, $this->outcome, CarbonImmutable::parse($this->stageDate), $this->user(), $this->stageNotes ?: null),
            'Caso encerrado.', ['form', 'outcome', 'stageNotes']);
    }

    /** Defaults when a stage form opens. */
    protected function prefillStage(): void
    {
        $this->stageDate = today()->toDateString();
        $this->stageNotes = '';
    }
}
