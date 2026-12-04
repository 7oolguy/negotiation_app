<?php

namespace App\Filament\Resources\Debts\Tables;

use App\Models\Debt;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class DebtsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('school.name')
                    ->searchable(),
                TextColumn::make('student.name')
                    ->searchable(),
                TextColumn::make('guardian.name')
                    ->searchable(),
                TextColumn::make('enrollmentContract.id')
                    ->searchable(),
                TextColumn::make('external_reference')
                    ->searchable(),
                TextColumn::make('principal_cents')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('interest_cents')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('fine_cents')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('correction_cents')
                    ->numeric()
                    ->sortable(),
                // Changed only on the case page (/app), through DebtLifecycleService.
                TextColumn::make('stage')
                    ->label('Etapa')
                    ->formatStateUsing(fn (string $state): string => Debt::STAGES[$state] ?? $state),
                TextColumn::make('situation')
                    ->label('Situação')
                    ->formatStateUsing(fn (string $state): string => Debt::SITUATIONS[$state] ?? $state),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TrashedFilter::make(),
            ])
            ->recordActions([
                // Operational work lives in the web app case page (/app/dividas/{id}).
                Action::make('openCase')
                    ->label('Abrir caso')
                    ->icon(Heroicon::ArrowTopRightOnSquare)
                    ->url(fn (Debt $record): string => route('app.debts.show', $record)),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }
}
