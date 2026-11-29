<?php

namespace App\Support;

use App\Filament\Pages\CollectorWorkspace;
use App\Filament\Pages\ManagerReports;
use App\Models\AttributionDecision;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoice;
use App\Models\Debt;
use App\Models\ExternalPaymentReport;
use App\Models\User;
use App\Services\LegalEscalationService;

/**
 * Sidebar of the staff area. Each desk is added here as it moves out of
 * Filament (one place to see what exists and who sees it). Items with a
 * "group" are rendered under that heading.
 */
class StaffNavigation
{
    /** @return list<array{label: string, url: string, active: bool, group: string|null}> */
    public static function for(User $user): array
    {
        $items = [
            ['label' => 'Início', 'route' => 'app.dashboard', 'visible' => true],
            ['label' => 'Mesa do Cobrador', 'route' => 'app.desk', 'visible' => CollectorWorkspace::canAccess()],
            ['label' => 'Dívidas', 'route' => 'app.debts.index', 'visible' => $user->can('viewAny', Debt::class), 'match' => 'app.debts.*'],
            ['label' => 'Mesa do Jurídico', 'route' => 'app.legal.desk', 'visible' => LegalEscalationService::isLegalUser($user)],
            ['label' => 'Casos judiciais', 'route' => 'app.legal.cases.index', 'visible' => LegalEscalationService::isLegalUser($user), 'match' => 'app.legal.cases.*'],
            // Finance roles only: same policies as the Filament resources they replace.
            ['label' => 'Fila de atribuição', 'route' => 'app.finance.attributions', 'visible' => $user->can('viewAny', AttributionDecision::class), 'group' => 'Financeiro'],
            ['label' => 'Pagamentos diretos', 'route' => 'app.finance.external-payments', 'visible' => $user->can('viewAny', ExternalPaymentReport::class), 'group' => 'Financeiro'],
            ['label' => 'Livro de comissões', 'route' => 'app.finance.commissions', 'visible' => $user->can('viewAny', CommissionEntry::class), 'group' => 'Financeiro'],
            ['label' => 'Faturas de comissão', 'route' => 'app.finance.invoices.index', 'visible' => $user->can('viewAny', CommissionInvoice::class), 'group' => 'Financeiro', 'match' => 'app.finance.invoices.*'],
            // Same rule as the Filament page (removed in Phase 7).
            ['label' => 'Relatórios gerenciais', 'route' => 'app.reports', 'visible' => ManagerReports::canAccess(), 'group' => 'Gestão'],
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
