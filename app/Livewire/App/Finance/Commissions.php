<?php

namespace App\Livewire\App\Finance;

use App\Livewire\App\Finance\Concerns\OperatesAsFinance;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\School;
use App\Services\AttributionService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Livro de comissões: append-only ledger (rows are never edited) with the
 * dispute flow: open, then uphold (invoiceable again) or cancel (reversal
 * entry). Rules live in AttributionService.
 */
#[Layout('components.layouts.app')]
#[Title('Livro de comissões')]
class Commissions extends Component
{
    use OperatesAsFinance, WithPagination;

    #[Url(as: 'escola')]
    public string $schoolId = '';

    /** '' all | '1' with an open dispute | '0' without. */
    #[Url(as: 'contestadas')]
    public string $disputed = '';

    /** Dispute reason or resolution, depending on the open form. */
    public string $notes = '';

    public function boot(): void
    {
        Gate::authorize('viewAny', CommissionEntry::class);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['schoolId', 'disputed'], true)) {
            $this->resetPage();
            $this->form = null;
        }
    }

    protected function prefill(): void
    {
        $this->reset('notes');
    }

    public function dispute(int $id, AttributionService $attribution): void
    {
        $entry = $this->entry($id);
        $this->validate(['notes' => ['required', 'string', 'max:5000']], [], ['notes' => 'motivo']);

        $this->attempt(fn () => $attribution->openDispute($entry, $this->notes, $this->user()), 'Contestação aberta.');
    }

    /** Uphold keeps the commission; cancel reverses what is still standing. */
    public function resolve(int $id, bool $upheld, AttributionService $attribution): void
    {
        $entry = $this->entry($id);
        $this->validate(['notes' => ['required', 'string', 'max:5000']], [], ['notes' => 'resolução']);

        $dispute = $entry->disputes()->where('status', CommissionDispute::STATUS_OPEN)->first();
        if ($dispute === null) {
            // Stale page: someone resolved it meanwhile.
            $this->flash = ['tone' => 'danger', 'message' => 'Esta contestação já foi resolvida.'];

            return;
        }

        $this->attempt(fn () => $attribution->resolveDispute($dispute, $upheld, $this->notes, $this->user()), 'Contestação resolvida.');
    }

    private function entry(int $id): CommissionEntry
    {
        return CommissionEntry::findOrFail($id);
    }

    public function render(): View
    {
        $openDispute = fn (Builder $d) => $d->where('status', CommissionDispute::STATUS_OPEN);

        return view('livewire.app.finance.commissions', [
            'entries' => CommissionEntry::query()
                ->with(['school', 'debt.student', 'invoiceLine.invoice', 'disputes'])
                ->when(ctype_digit($this->schoolId), fn (Builder $q) => $q->where('school_id', (int) $this->schoolId))
                ->when($this->disputed === '1', fn (Builder $q) => $q->whereHas('disputes', $openDispute))
                ->when($this->disputed === '0', fn (Builder $q) => $q->whereDoesntHave('disputes', $openDispute))
                ->orderByDesc('id')
                ->paginate(25),
            'schools' => School::query()->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
