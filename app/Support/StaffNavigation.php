<?php

namespace App\Support;

use App\Models\AttributionDecision;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
use App\Models\User;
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
            ['label' => 'Início', 'route' => 'app.dashboard', 'visible' => true],
            ['label' => 'Mesa do Cobrador', 'route' => 'app.desk', 'visible' => Gate::forUser($user)->allows('use-collector-desk')],
            ['label' => 'Dívidas', 'route' => 'app.debts.index', 'visible' => $user->can('viewAny', Debt::class), 'match' => 'app.debts.*'],
            ['label' => 'Mesa do Jurídico', 'route' => 'app.legal.desk', 'visible' => Gate::forUser($user)->allows('use-legal-desk')],
            ['label' => 'Casos judiciais', 'route' => 'app.legal.cases.index', 'visible' => Gate::forUser($user)->allows('use-legal-desk'), 'match' => 'app.legal.cases.*'],
            // Finance roles only (model policies).
            ['label' => 'Fila de atribuição', 'route' => 'app.finance.attributions', 'visible' => $user->can('viewAny', AttributionDecision::class), 'group' => 'Financeiro'],
            ['label' => 'Pagamentos diretos', 'route' => 'app.finance.external-payments', 'visible' => $user->can('viewAny', ExternalPaymentReport::class), 'group' => 'Financeiro'],
            ['label' => 'Livro de comissões', 'route' => 'app.finance.commissions', 'visible' => $user->can('viewAny', CommissionEntry::class), 'group' => 'Financeiro'],
            ['label' => 'Faturas de comissão', 'route' => 'app.finance.invoices.index', 'visible' => $user->can('viewAny', CommissionInvoice::class), 'group' => 'Financeiro', 'match' => 'app.finance.invoices.*'],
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
