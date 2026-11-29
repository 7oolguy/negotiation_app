<?php

namespace App\Livewire\App\Legal;

use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Mesa do Jurídico: what waits on the legal team today (deadlines in the
 * configured window, overdue in red; reviews awaiting a decision; approved
 * steps not yet executed). Read-only: work happens on the pages it links to.
 */
#[Layout('components.layouts.app')]
#[Title('Mesa do Jurídico')]
class Desk extends Component
{
    public function boot(): void
    {
        abort_unless(LegalEscalationService::isLegalUser(auth()->user()), 403);
    }

    public function render(): View
    {
        return view('livewire.app.legal.desk', [
            'd' => app(LegalEscalationService::class)->workspace(CarbonImmutable::today()),
            'window' => (int) config('legal.deadline_window_days'),
        ]);
    }
}
