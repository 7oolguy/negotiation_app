<?php

namespace App\Filament\Resources\Debts\RelationManagers;

use App\Filament\Concerns\RunsLegalActions;
use App\Filament\Resources\JudicialCases\JudicialCaseResource;
use App\Models\JudicialCase;
use App\Models\User;
use App\Services\LegalEscalationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Judicial track of the debt: open a review here, work the case on its own page. */
class JudicialCasesRelationManager extends RelationManager
{
    use RunsLegalActions;

    protected static string $relationship = 'judicialCases';

    protected static ?string $title = 'Judicial';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::isLegalUser();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['requester', 'reviewer']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Aberto em')->date('d/m/Y'),
                TextColumn::make('stage')->label('Etapa')->badge()
                    ->formatStateUsing(fn (string $state): string => JudicialCase::STAGES[$state] ?? $state)
                    ->color(fn (string $state): string => JudicialCaseResource::stageColor($state)),
                TextColumn::make('review_notes')->label('Fundamentos')->wrap()->limit(100),
                TextColumn::make('reviewer.name')->label('Decisão por')->placeholder('-')
                    ->description(fn (JudicialCase $r): ?string => $r->review_decision_notes),
                TextColumn::make('case_number')->label('Processo')->placeholder('-'),
            ])
            ->headerActions([
                Action::make('openReview')->label('Solicitar análise judicial')->icon(Heroicon::Scale)
                    ->visible(fn (): bool => self::isLegalUser())
                    ->schema([Textarea::make('review_notes')->label('Fundamentos')->required()->rows(3)])
                    ->action(fn (array $data) => self::runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->openJudicialReview($this->getOwnerRecord(), $data['review_notes'], $u),
                        'Análise judicial aberta',
                    )),
            ])
            ->recordActions([
                ...JudicialCaseResource::stageActions(),
                Action::make('openCase')->label('Abrir caso')->icon(Heroicon::ArrowTopRightOnSquare)->color('gray')
                    ->url(fn (JudicialCase $r): string => JudicialCaseResource::getUrl('view', ['record' => $r])),
            ])
            ->emptyStateHeading('Sem casos judiciais');
    }
}
