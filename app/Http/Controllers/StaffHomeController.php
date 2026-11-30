<?php

namespace App\Http\Controllers;

use App\Models\AttributionDecision;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * Staff home: one card per desk the user may open. Visibility uses the same
 * gates (AppServiceProvider) and policies that guard each desk.
 */
class StaffHomeController extends Controller
{
    public function __invoke(): View
    {
        $desks = [
            ['label' => 'Mesa do Cobrador', 'description' => 'Carteira atribuída e tarefas do dia.',
                'allowed' => fn () => Gate::allows('use-collector-desk'), 'url' => fn () => route('app.desk')],
            ['label' => 'Mesa do Jurídico', 'description' => 'Decisões pendentes e prazos.',
                'allowed' => fn () => Gate::allows('use-legal-desk'), 'url' => fn () => route('app.legal.desk')],
            ['label' => 'Atribuição de recuperações', 'description' => 'Fila do financeiro para comissão.',
                'allowed' => fn () => auth()->user()->can('viewAny', AttributionDecision::class), 'url' => fn () => route('app.finance.attributions')],
            ['label' => 'Relatórios gerenciais', 'description' => 'Canais, recuperação, produtividade e aging.',
                'allowed' => fn () => Gate::allows('view-manager-reports'), 'url' => fn () => route('app.reports')],
        ];

        return view('app.dashboard', [
            'desks' => collect($desks)
                ->filter(fn (array $d): bool => ($d['allowed'])())
                ->map(fn (array $d): array => ['label' => $d['label'], 'description' => $d['description'], 'url' => ($d['url'])()])
                ->values()
                ->all(),
        ]);
    }
}
