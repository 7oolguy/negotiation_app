<?php

namespace App\Filament\Pages;

use App\Services\LegalEscalationService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Mesa do Jurídico: what is waiting on the legal team today. Pending
 * reviews, approved steps not yet executed, and deadlines expiring within
 * config('legal.deadline_window_days'), overdue ones first. Work happens on
 * the debt view / case page the rows link to.
 */
class LegalWorkspace extends Page
{
    protected string $view = 'filament.pages.legal-workspace';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Scale;

    protected static ?string $navigationLabel = 'Mesa do Jurídico';

    protected static ?string $title = 'Mesa do Jurídico';

    protected static string|UnitEnum|null $navigationGroup = 'Jurídico';

    protected static ?string $slug = 'legal-workspace';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return LegalEscalationService::isLegalUser(Auth::user());
    }

    public function data(): array
    {
        return app(LegalEscalationService::class)->workspace(CarbonImmutable::today());
    }
}
