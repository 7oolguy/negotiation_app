<?php

namespace App\Filament\Concerns;

use App\Models\User;
use App\Services\LegalEscalationService;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/** Shared by the legal screens: every write goes through LegalEscalationService. */
trait RunsLegalActions
{
    /** Run a service call, surfacing rule violations as notifications. */
    public static function runLegal(callable $call, string $successTitle): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $call(app(LegalEscalationService::class), $user);
            Notification::make()->title($successTitle)->success()->send();
        } catch (DomainException $e) {
            Notification::make()->title('Operação bloqueada')->body($e->getMessage())->danger()->send();
        }
    }

    public static function isLegalUser(): bool
    {
        return LegalEscalationService::isLegalUser(Auth::user());
    }

    public static function isLegalApprover(): bool
    {
        return LegalEscalationService::isApprover(Auth::user());
    }
}
