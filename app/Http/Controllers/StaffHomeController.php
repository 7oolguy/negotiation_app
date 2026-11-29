<?php

namespace App\Http\Controllers;

use App\Filament\Pages\CollectorWorkspace;
use App\Filament\Pages\LegalWorkspace;
use App\Filament\Pages\ManagerReports;
use App\Filament\Resources\AttributionDecisions\AttributionDecisionResource;
use Illuminate\Contracts\View\View;

/**
 * Staff home. Until each desk is rebuilt in the web app it opens in the
 * current Filament page; visibility reuses those pages' own access rules.
 */
class StaffHomeController extends Controller
{
    public function __invoke(): View
    {
        $desks = [
            ['label' => 'Mesa do Cobrador', 'description' => 'Carteira atribuída e tarefas do dia.',
                'allowed' => fn () => CollectorWorkspace::canAccess(), 'url' => fn () => CollectorWorkspace::getUrl(panel: 'admin')],
            ['label' => 'Mesa do Jurídico', 'description' => 'Decisões pendentes e prazos.',
                'allowed' => fn () => LegalWorkspace::canAccess(), 'url' => fn () => LegalWorkspace::getUrl(panel: 'admin')],
            ['label' => 'Atribuição de recuperações', 'description' => 'Fila do financeiro para comissão.',
                'allowed' => fn () => AttributionDecisionResource::canViewAny(), 'url' => fn () => AttributionDecisionResource::getUrl(panel: 'admin')],
            ['label' => 'Relatórios gerenciais', 'description' => 'Canais, recuperação, produtividade e aging.',
                'allowed' => fn () => ManagerReports::canAccess(), 'url' => fn () => ManagerReports::getUrl(panel: 'admin')],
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
