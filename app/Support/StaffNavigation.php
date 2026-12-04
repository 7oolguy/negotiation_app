<?php

namespace App\Support;

use App\Models\Debt;
use App\Models\Payment;
use App\Models\User;
use App\Services\LegalEscalationService;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Gate;

/**
 * Sidebar of the staff area: one place to see which desks exist and who
 * sees them (same gates/policies that guard each desk). Items with a
 * "group" are rendered under that heading.
 */
class StaffNavigation
{
    /** @return list<array{label: string, url: string, active: bool, group: string|null}> */
    public static function for(User $user): array
    {
        $items = [
            ['label' => 'Painel', 'route' => 'app.dashboard', 'visible' => true],
            ['label' => 'Casos', 'route' => 'app.debts.index', 'visible' => $user->can('viewAny', Debt::class), 'match' => 'app.debts.*'],
            // Finance roles only (PaymentPolicy).
            ['label' => 'Pagamentos', 'route' => 'app.payments', 'visible' => $user->can('viewAny', Payment::class), 'group' => 'Financeiro'],
            ['label' => 'Prestação de contas', 'route' => 'app.statements', 'visible' => PaymentService::isFinance($user) || LegalEscalationService::isLegalUser($user), 'group' => 'Financeiro'],
            ['label' => 'Relatórios gerenciais', 'route' => 'app.reports', 'visible' => Gate::forUser($user)->allows('view-manager-reports'), 'group' => 'Gestão'],
        ];

        return collect($items)
            ->filter(fn (array $item): bool => $item['visible'])
            ->map(fn (array $item): array => [
                'label' => $item['label'],
                'url' => route($item['route']),
                'active' => request()->routeIs($item['match'] ?? $item['route']),
                'group' => $item['group'] ?? null,
            ])
            ->values()
            ->all();
    }
}
