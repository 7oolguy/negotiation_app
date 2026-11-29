<?php

namespace App\Livewire\Portal;

use App\Services\SchoolPortalMetrics;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Portal home: open, under agreement and confirmed received, for the user's schools. */
#[Layout('components.layouts.portal')]
#[Title('Início')]
class Dashboard extends Component
{
    public function render(): View
    {
        return view('livewire.portal.dashboard', [
            'metrics' => app(SchoolPortalMetrics::class)->for(auth()->user()),
        ]);
    }
}
