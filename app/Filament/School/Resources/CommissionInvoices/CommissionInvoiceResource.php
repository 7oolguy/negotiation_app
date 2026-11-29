<?php

namespace App\Filament\School\Resources\CommissionInvoices;

use App\Filament\School\Resources\CommissionInvoices\Pages\ListCommissionInvoices;
use App\Filament\School\Resources\CommissionInvoices\Pages\ViewCommissionInvoice;
use App\Filament\School\Resources\CommissionInvoices\RelationManagers\LinesRelationManager;
use App\Filament\Support\Money;
use App\Models\CommissionInvoice;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** The school's own commission invoices (read-only; disputes per entry). */
class CommissionInvoiceResource extends Resource
{
    protected static ?string $model = CommissionInvoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::DocumentCurrencyDollar;

    protected static ?string $modelLabel = 'Fatura de Comissão';

    protected static ?string $pluralModelLabel = 'Faturas de Comissão';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSchoolScoped();
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && Auth::user()->canAccessSchoolId((int) $record->school_id);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();
        $query = parent::getEloquentQuery();

        return $user instanceof User && $user->isSchoolScoped()
            ? $query->whereIn('school_id', $user->schools()->select('schools.id'))
            : $query->whereRaw('1 = 0');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            TextEntry::make('school.name')->label('Escola'),
            TextEntry::make('period_start')->label('Competência')->date('m/Y'),
            TextEntry::make('total_cents')->label('Total')->formatStateUsing(fn (int $state): string => Money::brl($state)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // Filament injects closure arguments by name: it must be $query.
            ->modifyQueryUsing(fn (Builder $query) => $query->with('school')->withCount('lines'))
            ->defaultSort('period_start', 'desc')
            ->columns([
                TextColumn::make('period_start')->label('Competência')->date('m/Y'),
                TextColumn::make('school.name')->label('Escola'),
                TextColumn::make('lines_count')->label('Lançamentos'),
                TextColumn::make('total_cents')->label('Total')->formatStateUsing(fn (int $state): string => Money::brl($state))->weight('bold'),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('csv')->label('CSV')->icon(Heroicon::ArrowDownTray)->color('gray')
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
