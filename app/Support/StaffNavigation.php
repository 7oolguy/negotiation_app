<?php

namespace App\Support;

use App\Filament\Pages\CollectorWorkspace;
use App\Models\Debt;
use App\Models\User;
use App\Services\LegalEscalationService;

/**
 * Sidebar of the staff area. Each desk is added here as it moves out of
 * Filament (one place to see what exists and who sees it).
 */
class StaffNavigation
{
    /** @return list<array{label: string, url: string, active: bool}> */
    public static function for(User $user): array
    {
        $items = [
            ['label' => 'Início', 'route' => 'app.dashboard', 'visible' => true],
            ['label' => 'Mesa do Cobrador', 'route' => 'app.desk', 'visible' => CollectorWorkspace::canAccess()],
            ['label' => 'Dívidas', 'route' => 'app.debts.index', 'visible' => $user->can('viewAny', Debt::class), 'match' => 'app.debts.*'],
            ['label' => 'Mesa do Jurídico', 'route' => 'app.legal.desk', 'visible' => LegalEscalationService::isLegalUser($user)],
            ['label' => 'Casos judiciais', 'route' => 'app.legal.cases.index', 'visible' => LegalEscalationService::isLegalUser($user), 'match' => 'app.legal.cases.*'],
        ];

        return collect($items)
            ->filter(fn (array $item): bool => $item['visible'])
            ->map(fn (array $item): array => [
                'label' => $item['label'],
                'url' => route($item['route']),
                'active' => request()->routeIs($item['match'] ?? $item['route']),
            ])
            ->values()
            ->all();
    }
}
