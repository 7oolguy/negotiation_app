<?php

namespace App\Filament\Resources\JudicialCases\Pages;

use App\Filament\Resources\JudicialCases\JudicialCaseResource;
use App\Models\JudicialCase;
use Filament\Resources\Pages\ViewRecord;

/**
 * @property JudicialCase $record
 */
class ViewJudicialCase extends ViewRecord
{
    protected static string $resource = JudicialCaseResource::class;

    protected function getHeaderActions(): array
    {
        return JudicialCaseResource::stageActions();
    }
}
