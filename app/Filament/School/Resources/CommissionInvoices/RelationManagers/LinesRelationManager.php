<?php

namespace App\Filament\School\Resources\CommissionInvoices\RelationManagers;

use App\Filament\Support\Money;
use App\Models\CommissionDispute;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoiceLine;
use App\Models\User;
use App\Services\AttributionService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Invoice entries; the school can contest a commission, which finance then resolves. */
class LinesRelationManager extends RelationManager
{
    protected static string $relationship = 'lines';

    protected static ?string $title = 'Lançamentos';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['entry.debt.student', 'entry.disputes']))
            ->columns([
                TextColumn::make('entry.debt.student.name')->label('Aluno'),
                TextColumn::make('entry.type')->label('Tipo')
                    ->formatStateUsing(fn (string $state): string => $state === CommissionEntry::TYPE_REVERSAL ? 'Estorno / crédito' : 'Comissão'),
                TextColumn::make('entry.base_cents')->label('Base')->formatStateUsing(fn (int $state): string => Money::brl($state)),
                TextColumn::make('entry.rate_bps')->label('Taxa')->formatStateUsing(fn (int $state): string => Money::bps($state)),
                TextColumn::make('amount_cents')->label('Valor')->formatStateUsing(fn (int $state): string => Money::brl($state)),
                TextColumn::make('dispute')->label('Contestação')->badge()
                    ->state(fn (CommissionInvoiceLine $r): ?string => match ($r->entry->disputes->sortByDesc('id')->first()?->status) {
                        CommissionDispute::STATUS_OPEN => 'Em análise',
                        CommissionDispute::STATUS_UPHELD => 'Mantida',
                        CommissionDispute::STATUS_CANCELLED => 'Cancelada (crédito)',
                        default => null,
                    })
                    ->placeholder('—'),
            ])
            ->recordActions([
                Action::make('dispute')
                    ->label('Contestar')
                    ->color('warning')
                    ->visible(fn (CommissionInvoiceLine $r): bool => $r->entry->type === CommissionEntry::TYPE_COMMISSION
                        && ! $r->entry->disputes->contains('status', CommissionDispute::STATUS_OPEN))
                    ->modalDescription('O escritório analisa a contestação. Se procedente, o valor volta como crédito na próxima fatura.')
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->rows(3)])
                    ->action(function (CommissionInvoiceLine $record, array $data): void {
                        $user = Auth::user();
                        abort_unless($user instanceof User, 403);

                        try {
                            app(AttributionService::class)->openDispute($record->entry, $data['reason'], $user);
                            Notification::make()->title('Contestação enviada')->success()->send();
                        } catch (DomainException $e) {
                            Notification::make()->title('Não foi possível contestar')->body($e->getMessage())->danger()->send();
                        }
                    }),
            ]);
    }
}
