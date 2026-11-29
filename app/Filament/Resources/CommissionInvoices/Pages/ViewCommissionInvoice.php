<?php

namespace App\Filament\Resources\CommissionInvoices\Pages;

use App\Filament\Resources\CommissionInvoices\CommissionInvoiceResource;
use App\Models\CommissionInvoice;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property CommissionInvoice $record
 */
class ViewCommissionInvoice extends ViewRecord
{
    protected static string $resource = CommissionInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('csv')
                ->label('Exportar CSV')->icon(Heroicon::ArrowDownTray)
                ->url(fn (): string => route('commission-invoices.csv', $this->record)),
            Action::make('pdf')->label('Exportar PDF')->icon(Heroicon::DocumentArrowDown)->color('gray')
                ->url(fn (): string => route('commission-invoices.pdf', $this->record)),
        ];
    }
}
