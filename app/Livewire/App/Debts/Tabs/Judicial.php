<?php

namespace App\Livewire\App\Debts\Tabs;

use App\Livewire\App\Debts\Concerns\OperatesOnLegalTrack;
use App\Livewire\App\Legal\Concerns\RunsJudicialStages;
use App\Models\JudicialCase;
use App\Services\LegalEscalationService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Judicial track of a debt: open a review and run its stages here; deadlines and expenses live on the case page. */
class Judicial extends Component
{
    use OperatesOnLegalTrack, RunsJudicialStages;

    public string $reviewNotes = '';

    protected function prefill(): void
    {
        $this->prefillStage();
    }

    public function openReview(LegalEscalationService $legal): void
    {
        $this->validate(['reviewNotes' => ['required', 'string', 'max:5000']], [], ['reviewNotes' => 'fundamentos']);

        $this->attempt(fn () => $legal->openJudicialReview($this->debt, $this->reviewNotes, $this->user()), 'Análise judicial aberta.', ['form', 'reviewNotes']);
    }

    /** Case of THIS debt only (ids come from the browser). */
    protected function judicialCase(int $id): JudicialCase
    {
        return $this->debt->judicialCases()->whereKey($id)->firstOrFail();
    }

    public function render(): View
    {
        return view('livewire.app.debts.tabs.judicial', [
            'cases' => $this->debt->judicialCases()->with(['requester', 'reviewer'])->latest()->get(),
        ]);
    }
}
