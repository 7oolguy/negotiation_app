<?php

namespace App\Filament\School\Widgets;

use App\Filament\Support\Money;
use App\Models\User;
use App\Services\SchoolPortalMetrics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

/** Portal headline figures: open, under agreement, and confirmed receipts. */
class SchoolOverviewWidget extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    // Headline figures should render with the page, not after a lazy round-trip.
    protected static bool $isLazy = false;

    protected function getStats(): array
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return [];
        }

        $m = app(SchoolPortalMetrics::class)->for($user);

        return [
            Stat::make('Em aberto', Money::brl($m['open_cents']))
                ->description($m['debts_in_collection'].' dívidas em acompanhamento'),
            Stat::make('Em acordo (a receber)', Money::brl($m['agreement_open_cents']))
                ->description($m['active_agreements'].' acordos vigentes'),
            Stat::make('Recebido (confirmado)', Money::brl($m['recovered_cents']))
                ->description(Money::brl($m['recovered_month_cents']).' neste mês')
                ->color('success'),
        ];
    }
}
