<?php

namespace App\Filament\Resources\CommissionInvoices\RelationManagers;

use App\Filament\Support\Money;
use App\Models\CommissionEntry;
use App\Models\CommissionInvoiceLine;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class LinesRelationManager extends RelationManager
{
    protected static string $relationship = 'lines';

    protected static ?string $title = 'Lançamentos';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('entry.debt.student'))
            ->columns([
                TextColumn::make('entry.created_at')->label('Lançado em')->dateTime('d/m/Y'),
                TextColumn::make('entry.debt_id')->label('Dívida')
                    ->formatStateUsing(fn (int $state, CommissionInvoiceLine $r): string => "#{$state} · {$r->entry->debt?->student?->name}"),
                TextColumn::make('entry.type')->label('Tipo')
                    ->formatStateUsing(fn (string $state): string => $state === CommissionEntry::TYPE_REVERSAL ? 'Estorno / crédito' : 'Comissão'),
                TextColumn::make('entry.base_cents')->label('Base')->formatStateUsing(fn (int $state): string => Money::brl($state)),
                TextColumn::make('entry.rate_bps')->label('Taxa')->formatStateUsing(fn (int $state): string => Money::bps($state)),
                TextColumn::make('amount_cents')->label('Valor')->formatStateUsing(fn (int $state): string => Money::brl($state)),
            ]);
    }
}
