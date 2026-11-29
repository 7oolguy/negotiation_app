<?php

namespace App\Filament\Resources\JudicialCases;

use App\Filament\Concerns\RunsLegalActions;
use App\Filament\Resources\Debts\DebtResource;
use App\Filament\Resources\JudicialCases\Pages\ListJudicialCases;
use App\Filament\Resources\JudicialCases\Pages\ViewJudicialCase;
use App\Filament\Resources\JudicialCases\RelationManagers\EventsRelationManager;
use App\Filament\Support\Money;
use App\Models\JudicialCase;
use App\Models\User;
use App\Services\LegalEscalationService;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Judicial cases (legal team only). Cases are opened from the debt view;
 * every stage change goes through LegalEscalationService.
 */
class JudicialCaseResource extends Resource
{
    use RunsLegalActions;

    protected static ?string $model = JudicialCase::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Scale;

    protected static ?string $modelLabel = 'Caso Judicial';

    protected static ?string $pluralModelLabel = 'Casos Judiciais';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|UnitEnum|null $navigationGroup = 'Jurídico';

    protected static ?int $navigationSort = 2;

    public static function stageColor(string $stage): string
    {
        return match ($stage) {
            JudicialCase::STAGE_REVIEW, JudicialCase::STAGE_FILING_APPROVED => 'warning',
            JudicialCase::STAGE_FILED => 'danger',
            default => 'gray',
        };
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(4)->components([
            TextEntry::make('debt.guardian.name')->label('Responsável')
                ->url(fn (JudicialCase $r): string => DebtResource::getUrl('view', ['record' => $r->debt_id])),
            TextEntry::make('debt.school.name')->label('Escola'),
            TextEntry::make('stage')->label('Etapa')->badge()
                ->formatStateUsing(fn (string $state): string => JudicialCase::STAGES[$state] ?? $state)
                ->color(fn (string $state): string => self::stageColor($state)),
            TextEntry::make('expenses')->label('Despesas')->state(fn (JudicialCase $r): string => Money::brl($r->expensesCents())),
            TextEntry::make('review_notes')->label('Fundamentos da análise')->columnSpan(2),
            TextEntry::make('review_decision_notes')->label('Decisão')->placeholder('-')->columnSpan(2)
                ->helperText(fn (JudicialCase $r): ?string => $r->reviewer ? "{$r->reviewer->name} · {$r->reviewed_at?->format('d/m/Y H:i')}" : null),
            TextEntry::make('case_number')->label('Processo')->placeholder('-'),
            TextEntry::make('court')->label('Vara / tribunal')->placeholder('-'),
            TextEntry::make('lawyer_name')->label('Advogado')->placeholder('-')
                ->helperText(fn (JudicialCase $r): ?string => $r->lawyer_oab ? "OAB {$r->lawyer_oab}" : null),
            TextEntry::make('filed_on')->label('Ajuizado em')->date('d/m/Y')->placeholder('-'),
            TextEntry::make('outcome')->label('Desfecho')->placeholder('-')
                ->helperText(fn (JudicialCase $r): ?string => $r->closed_on ? 'Encerrado em '.$r->closed_on->format('d/m/Y') : null),
            TextEntry::make('closure_notes')->label('Notas de encerramento')->placeholder('-')->columnSpan(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['debt.school', 'debt.guardian']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Aberto em')->date('d/m/Y')->sortable(),
                TextColumn::make('debt.guardian.name')->label('Responsável')->searchable(),
                TextColumn::make('debt.school.name')->label('Escola'),
                TextColumn::make('stage')->label('Etapa')->badge()
                    ->formatStateUsing(fn (string $state): string => JudicialCase::STAGES[$state] ?? $state)
                    ->color(fn (string $state): string => self::stageColor($state)),
                TextColumn::make('case_number')->label('Processo')->placeholder('-')->searchable(),
                TextColumn::make('court')->label('Vara')->placeholder('-')->toggleable(),
            ])
            ->filters([SelectFilter::make('stage')->label('Etapa')->options(JudicialCase::STAGES)])
            ->recordActions([ViewAction::make()]);
    }

    /** Stage actions, shared by the case page and the debt view. @return list<Action> */
    public static function stageActions(): array
    {
        return [
            Action::make('approveFiling')->label('Aprovar ajuizamento')->icon(Heroicon::CheckCircle)->color('success')
                ->visible(fn (JudicialCase $record): bool => $record->stage === JudicialCase::STAGE_REVIEW && self::isLegalApprover())
                ->schema([Textarea::make('notes')->label('Fundamentação')->required()->rows(3)])
                ->action(fn (JudicialCase $record, array $data) => self::runLegal(
                    fn (LegalEscalationService $s, User $u) => $s->decideJudicialReview($record, true, $data['notes'], $u),
                    'Ajuizamento aprovado',
                )),
            Action::make('notFile')->label('Não ajuizar')->icon(Heroicon::NoSymbol)->color('gray')
                ->visible(fn (JudicialCase $record): bool => $record->stage === JudicialCase::STAGE_REVIEW && self::isLegalApprover())
                ->schema([Textarea::make('notes')->label('Fundamentação')->required()->rows(3)])
                ->action(fn (JudicialCase $record, array $data) => self::runLegal(
                    fn (LegalEscalationService $s, User $u) => $s->decideJudicialReview($record, false, $data['notes'], $u),
                    'Decisão registrada',
                )),
            Action::make('registerFiling')->label('Registrar ajuizamento')->icon(Heroicon::Scale)->color('danger')
                ->visible(fn (JudicialCase $record): bool => $record->stage === JudicialCase::STAGE_FILING_APPROVED && self::isLegalUser())
                ->schema([
                    TextInput::make('lawyer_name')->label('Advogado')->required(),
                    TextInput::make('lawyer_oab')->label('OAB'),
                    TextInput::make('court')->label('Vara / tribunal')->required(),
                    TextInput::make('case_number')->label('Número do processo')->required(),
                    DatePicker::make('filed_on')->label('Data do ajuizamento')->maxDate(now())->default(now())->required(),
                ])
                ->action(fn (JudicialCase $record, array $data) => self::runLegal(
                    fn (LegalEscalationService $s, User $u) => $s->registerFiling($record, $data, $u),
                    'Ajuizamento registrado',
                )),
            Action::make('closeCase')->label('Encerrar caso')->icon(Heroicon::LockClosed)->color('gray')
                ->visible(fn (JudicialCase $record): bool => in_array($record->stage, [JudicialCase::STAGE_FILED, JudicialCase::STAGE_FILING_APPROVED], true) && self::isLegalUser())
                ->schema([
                    TextInput::make('outcome')->label('Desfecho')->required()->placeholder('Ex.: sentença, acordo judicial, desistência'),
                    DatePicker::make('closed_on')->label('Data de encerramento')->maxDate(now())->default(now())->required(),
                    Textarea::make('notes')->label('Notas')->rows(2),
                ])
                ->action(fn (JudicialCase $record, array $data) => self::runLegal(
                    fn (LegalEscalationService $s, User $u) => $s->closeJudicialCase($record, $data['outcome'], CarbonImmutable::parse($data['closed_on']), $u, $data['notes'] ?? null),
                    'Caso encerrado',
                )),
        ];
    }

    public static function getRelations(): array
    {
        return [EventsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJudicialCases::route('/'),
            'view' => ViewJudicialCase::route('/{record}'),
        ];
    }
}
