<?php

namespace App\Support;

use App\Models\JudicialCase;

/** Badge tone of a judicial stage, shared by the legal screens of the web app. */
class JudicialPresenter
{
    public static function stageTone(string $stage): string
    {
        return match ($stage) {
            JudicialCase::STAGE_REVIEW, JudicialCase::STAGE_FILING_APPROVED => 'warning',
            JudicialCase::STAGE_FILED => 'danger',
            default => 'neutral',
        };
    }
}
