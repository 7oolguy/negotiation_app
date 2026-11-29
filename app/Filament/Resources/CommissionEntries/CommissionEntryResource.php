<?php

namespace App\Filament\Resources\CommissionEntries;

use App\Filament\Resources\AttributionDecisions\AttributionDecisionResource;
use App\Filament\Resources\CommissionEntries\Pages\ListCommissionEntries;
use App\Filament\Resources\Debts\Pages\ViewDebt;
use App\Filament\Support\Money;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\User;
use App\Services\AttributionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Read-only commission ledger with dispute handling. Rows are never edited. */
class CommissionEntryResource extends Resource
{
    protected static ?string $model = CommissionEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::ReceiptPercent;

    protected static ?string $modelLabel = 'Comissão';

    protected static ?string $pluralModelLabel = 'Comissões';

    protected static string|UnitEnum|null $navigationGroup = 'Financeiro';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['school', 'debt.student', 'invoiceLine.invoice', 'disputes']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Lançado em')->dateTime('d/m/Y H:i'),
                TextColumn::make('school.name')->label('Escola'),
                TextColumn::make('debt_id')->label('Dívida')
                    ->formatStateUsing(fn (int $state, CommissionEntry $r): string => "#{$state} · {$r->debt?->student?->name}")
                    ->url(fn (CommissionEntry $r): string => ViewDebt::getUrl(['record' => $r->debt_id])),
                TextColumn::make('type')->label('Tipo')->badge()
                    ->formatStateUsing(fn (string $state, CommissionEntry $r): string => $state === CommissionEntry::TYPE_REVERSAL ? 'Estorno' : 'Comissão')
                    ->color(fn (string $state): string => $state === CommissionEntry::TYPE_REVERSAL ? 'danger' : 'success')
                    ->description(fn (CommissionEntry $r): ?string => $r->reason),
                TextColumn::make('base_cents')->label('Base')->formatStateUsing(fn (int $state): string => Money::brl($state)),
                TextColumn::make('rate_bps')->label('Taxa')->formatStateUsing(fn (int $state): string => Money::bps($state)),
                TextColumn::make('amount_cents')->label('Valor')->formatStateUsing(fn (int $state): string => Money::brl($state))->weight('bold'),
                TextColumn::make('situation')->label('Situação')->badge()
                    ->state(fn (CommissionEntry $r): string => match (true) {
                        $r->disputes->contains('status', CommissionDispute::STATUS_OPEN) => 'Contestada (retida)',
                        $r->invoiceLine !== null => 'Faturada · '.$r->invoiceLine->invoice->period_start->format('m/Y'),
                        default => 'A faturar',
                    })
                    ->color(fn (string $state): string => str_starts_with($state, 'Contestada') ? 'warning' : (str_starts_with($state, 'Faturada') ? 'gray' : 'info')),
            ])
            ->filters([
                SelectFilter::make('school_id')->label('Escola')->relationship('school', 'name'),
                TernaryFilter::make('disputed')->label('Contestadas')
                    // Filament injects these closure arguments by name: they must be $query.
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('disputes', fn (Builder $d) => $d->where('status', CommissionDispute::STATUS_OPEN)),
                        false: fn (Builder $query) => $query->whereDoesntHave('disputes', fn (Builder $d) => $d->where('status', CommissionDispute::STATUS_OPEN)),
                    ),
            ])
            ->recordActions([
                Action::make('dispute')
                    ->label('Contestar')->icon(Heroicon::ExclamationTriangle)->color('warning')
                    ->visible(fn (CommissionEntry $r): bool => $r->type === CommissionEntry::TYPE_COMMISSION
                        && ! $r->disputes->contains('status', CommissionDispute::STATUS_OPEN))
                    ->modalDescription('A comissão fica fora das faturas até a contestação ser resolvida.')
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->rows(2)])
                    ->action(fn (CommissionEntry $record, array $data) => AttributionDecisionResource::run(
                        fn (AttributionService $s, User $u) => $s->openDispute($record, $data['reason'], $u),
                        'Contestação aberta',
                    )),
                self::resolveAction('uphold', 'Manter comissão', true, Heroicon::CheckCircle, 'success'),
                self::resolveAction('cancel', 'Cancelar comissão', false, Heroicon::XCircle, 'danger'),
            ]);
    }

    private static function resolveAction(string $name, string $label, bool $upheld, Heroicon $icon, string $color): Action
    {
        return Action::make($name)
            ->label($label)->icon($icon)->color($color)
            ->visible(fn (CommissionEntry $r): bool => $r->disputes->contains('status', CommissionDispute::STATUS_OPEN))
            ->modalDescription(fn (CommissionEntry $r): string => 'Contestação: '.$r->disputes->firstWhere('status', CommissionDispute::STATUS_OPEN)?->reason
                .($upheld ? '' : ' · Cancelar gera um estorno; se já faturada, vira crédito na próxima fatura.'))
            ->schema([Textarea::make('resolution')->label('Resolução')->required()->rows(2)])
            ->action(fn (CommissionEntry $record, array $data) => AttributionDecisionResource::run(
                fn (AttributionService $s, User $u) => $s->resolveDispute(
                    $record->disputes()->where('status', CommissionDispute::STATUS_OPEN)->firstOrFail(), $upheld, $data['resolution'], $u,
                ),
                'Contestação resolvida',
            ));
    }

    public static function getPages(): array
    {
        return ['index' => ListCommissionEntries::route('/')];
    }
}
