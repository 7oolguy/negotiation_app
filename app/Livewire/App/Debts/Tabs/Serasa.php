<?php

namespace App\Livewire\App\Debts\Tabs;

use App\Livewire\App\Debts\Concerns\OperatesOnLegalTrack;
use App\Models\SerasaRecord;
use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Serasa track of a debt: request (with private evidence) or document the
 * decision not to negativate, approve/reject (approver, not the requester),
 * then register inclusion and exclusion. Rules live in LegalEscalationService.
 */
class Serasa extends Component
{
    use OperatesOnLegalTrack, WithFileUploads;

    public string $analysisNotes = '';

    /** @var TemporaryUploadedFile|null */
    public $evidence = null;

    /** Skip justification, decision notes or exclusion reason, depending on the open form. */
    public string $notes = '';

    public string $date = '';

    protected function prefill(): void
    {
        $this->date = today()->toDateString();
        $this->notes = '';
    }

    public function requestNegativation(LegalEscalationService $legal): void
    {
        $this->validate([
            'analysisNotes' => ['required', 'string', 'max:5000'],
            'evidence' => ['nullable', 'file', 'max:10240'],
        ], [], ['analysisNotes' => 'análise', 'evidence' => 'documentos de suporte']);

        $path = $this->evidence?->store('legal/serasa', 'private');
        $this->attemptWithUpload($path, fn () => $legal->requestSerasa($this->debt, $this->analysisNotes, $this->user(), $path, $this->evidence?->getClientOriginalName()),
            'Negativação enviada para aprovação.', ['form', 'analysisNotes', 'evidence']);
    }

    public function skipNegativation(LegalEscalationService $legal): void
    {
        $this->validate(['notes' => ['required', 'string', 'max:5000']], [], ['notes' => 'justificativa']);

        $this->attempt(fn () => $legal->skipSerasa($this->debt, $this->notes, $this->user()), 'Decisão registrada.', ['form', 'notes']);
    }

    public function decide(int $id, bool $approve, LegalEscalationService $legal): void
    {
        $record = $this->record($id);
        if (! $approve) {
            $this->validate(['notes' => ['required', 'string']], [], ['notes' => 'motivo']);
        }

        // Approver role and requester != approver are enforced by the service.
        $this->attempt(fn () => $legal->decideSerasa($record, $approve, $this->user(), $this->notes ?: null),
            $approve ? 'Negativação aprovada.' : 'Negativação rejeitada.', ['form', 'notes']);
    }

    public function registerInclusion(int $id, LegalEscalationService $legal): void
    {
        $record = $this->record($id);
        $this->validate(['date' => ['required', 'date']], [], ['date' => 'data da inclusão']);

        $this->attempt(fn () => $legal->includeSerasa($record, CarbonImmutable::parse($this->date), $this->user()), 'Inclusão registrada.', ['form']);
    }

    public function registerExclusion(int $id, LegalEscalationService $legal): void
    {
        $record = $this->record($id);
        $this->validate(['date' => ['required', 'date'], 'notes' => ['required', 'string']], [], ['date' => 'data da exclusão', 'notes' => 'motivo']);

        $this->attempt(fn () => $legal->excludeSerasa($record, CarbonImmutable::parse($this->date), $this->notes, $this->user()), 'Exclusão registrada.', ['form', 'notes']);
    }

    /** Record of THIS debt only (ids come from the browser). */
    private function record(int $id): SerasaRecord
    {
        return $this->debt->serasaRecords()->whereKey($id)->firstOrFail();
    }

    public function render(): View
    {
        return view('livewire.app.debts.tabs.serasa', [
            'records' => $this->debt->serasaRecords()->with(['requester', 'decider'])->latest()->get(),
        ]);
    }
}
