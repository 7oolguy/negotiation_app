<?php

namespace App\Filament\Resources\JudicialCases\RelationManagers;

use App\Filament\Concerns\RunsLegalActions;
use App\Filament\Support\Money;
use App\Models\JudicialCase;
use App\Models\JudicialCaseEvent;
use App\Models\User;
use App\Services\LegalEscalationService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Deadlines, hearings, expenses and docket movements of a case. */
class EventsRelationManager extends RelationManager
{
    use RunsLegalActions;

    protected static string $relationship = 'events';

    protected static ?string $title = 'Prazos, audiências e despesas';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('occurs_at', 'desc')
            ->columns([
                TextColumn::make('occurs_at')->label('Data')->dateTime('d/m/Y H:i')->sortable()
                    ->color(fn (JudicialCaseEvent $r): ?string => $r->completed_at === null && $r->occurs_at->isPast() ? 'danger' : null),
                TextColumn::make('type')->label('Tipo')->badge()
                    ->formatStateUsing(fn (string $state): string => JudicialCaseEvent::TYPES[$state] ?? $state),
                TextColumn::make('title')->label('Descrição')->wrap()->description(fn (JudicialCaseEvent $r): ?string => $r->notes),
                TextColumn::make('amount_cents')->label('Valor')->placeholder('-')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : Money::brl($state)),
                TextColumn::make('completed_at')->label('Situação')->badge()
                    ->state(fn (JudicialCaseEvent $r): string => $r->completed_at ? 'Concluído' : 'Pendente')
                    ->color(fn (JudicialCaseEvent $r): string => $r->completed_at ? 'success' : 'warning'),
            ])
            ->filters([SelectFilter::make('type')->label('Tipo')->options(JudicialCaseEvent::TYPES)])
            ->headerActions([
                Action::make('addEvent')->label('Lançar evento')->icon(Heroicon::Plus)
                    ->visible(fn (): bool => self::isLegalUser()
                        && in_array($this->getOwnerRecord()->stage, [JudicialCase::STAGE_FILING_APPROVED, JudicialCase::STAGE_FILED], true))
                    ->schema([
                        Select::make('type')->label('Tipo')->options(JudicialCaseEvent::TYPES)->required()->live(),
                        TextInput::make('title')->label('Descrição')->required(),
                        DateTimePicker::make('occurs_at')->label('Data / vencimento')->default(now())->required(),
                        TextInput::make('amount')->label('Valor (R$)')->numeric()->minValue(0.01)
                            ->visible(fn (Get $get): bool => $get('type') === JudicialCaseEvent::TYPE_EXPENSE)
                            ->required(fn (Get $get): bool => $get('type') === JudicialCaseEvent::TYPE_EXPENSE),
                        Textarea::make('notes')->label('Observações')->rows(2),
                    ])
                    ->action(function (array $data): void {
                        // Reais typed by the user -> integer cents; round() absorbs float representation error.
                        $data['amount_cents'] = filled($data['amount'] ?? null) ? (int) round((float) $data['amount'] * 100) : null;
                        self::runLegal(
                            fn (LegalEscalationService $s, User $u) => $s->addCaseEvent($this->getOwnerRecord(), $data, $u),
                            'Evento lançado',
                        );
                    }),
            ])
            ->recordActions([
                Action::make('complete')->label('Concluir')->icon(Heroicon::Check)->color('success')
                    ->visible(fn (JudicialCaseEvent $r): bool => $r->completed_at === null && self::isLegalUser())
                    ->requiresConfirmation()
                    ->action(fn (JudicialCaseEvent $record) => self::runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->completeCaseEvent($record, $u),
                        'Evento concluído',
                    )),
            ])
            ->emptyStateHeading('Nenhum evento lançado');
    }
}
