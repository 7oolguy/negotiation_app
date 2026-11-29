<?php

namespace App\Filament\Resources\CommissionInvoices;

use App\Filament\Resources\CommissionInvoices\Pages\ListCommissionInvoices;
use App\Filament\Resources\CommissionInvoices\Pages\ViewCommissionInvoice;
use App\Filament\Resources\CommissionInvoices\RelationManagers\LinesRelationManager;
use App\Filament\Support\Money;
use App\Models\CommissionInvoice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Issued monthly commission invoices. Created only by MonthlyClosingService. */
class CommissionInvoiceResource extends Resource
{
    protected static ?string $model = CommissionInvoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::DocumentCurrencyDollar;

    protected static ?string $modelLabel = 'Fatura de Comissão';

    protected static ?string $pluralModelLabel = 'Faturas de Comissão';

    // Keep pt-BR casing; Filament would title-case it to "Faturas De Comissão".
    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(4)->components([
            TextEntry::make('school.name')->label('Escola'),
            TextEntry::make('period_start')->label('Competência')->date('m/Y'),
            TextEntry::make('total_cents')->label('Total')->formatStateUsing(fn (int $state): string => Money::brl($state)),
            TextEntry::make('created_at')->label('Fechada em')->dateTime('d/m/Y H:i'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('school')->withCount('lines'))
            ->defaultSort('period_start', 'desc')
            ->columns([
                TextColumn::make('period_start')->label('Competência')->date('m/Y')->sortable(),
                TextColumn::make('school.name')->label('Escola')->searchable(),
                TextColumn::make('lines_count')->label('Lançamentos'),
                TextColumn::make('total_cents')->label('Total')->formatStateUsing(fn (int $state): string => Money::brl($state))->weight('bold'),
                TextColumn::make('created_at')->label('Fechada em')->dateTime('d/m/Y H:i'),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('csv')
                    ->label('CSV')->icon(Heroicon::ArrowDownTray)->color('gray')
                    ->url(fn (CommissionInvoice $r): string => route('commission-invoices.csv', $r)),
                Action::make('pdf')->label('PDF')->icon(Heroicon::DocumentArrowDown)->color('gray')
                    ->url(fn (CommissionInvoice $r): string => route('commission-invoices.pdf', $r)),
            ]);
    }

    public static function getRelations(): array
    {
        return [LinesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCommissionInvoices::route('/'),
            'view' => ViewCommissionInvoice::route('/{record}'),
        ];
    }
}
