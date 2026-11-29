<?php

namespace App\Filament\Resources\SchoolPaymentAccounts\Pages;

use App\Filament\Resources\SchoolPaymentAccounts\SchoolPaymentAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSchoolPaymentAccounts extends ListRecords
{
    protected static string $resource = SchoolPaymentAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
