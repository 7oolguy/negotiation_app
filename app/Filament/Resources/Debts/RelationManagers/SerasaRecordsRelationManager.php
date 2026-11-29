<?php

namespace App\Filament\Resources\Debts\RelationManagers;

use App\Filament\Concerns\RunsLegalActions;
use App\Models\SerasaRecord;
use App\Models\User;
use App\Services\LegalEscalationService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Serasa analysis/approval/inclusion inside the debt case view (legal team only). */
class SerasaRecordsRelationManager extends RelationManager
{
    use RunsLegalActions;

    protected static string $relationship = 'serasaRecords';

    protected static ?string $title = 'Serasa';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::isLegalUser();
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['requester', 'decider']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Solicitado em')->dateTime('d/m/Y H:i'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => SerasaRecord::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        SerasaRecord::STATUS_PENDING_REVIEW, SerasaRecord::STATUS_APPROVED => 'warning',
                        SerasaRecord::STATUS_INCLUDED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('analysis_notes')->label('Análise / justificativa')->wrap()->limit(120)
                    ->state(fn (SerasaRecord $r): ?string => $r->analysis_notes ?? $r->skip_justification),
                TextColumn::make('requester.name')->label('Solicitante'),
                TextColumn::make('decider.name')->label('Decisão por')->placeholder('-')
                    ->description(fn (SerasaRecord $r): ?string => $r->decision_notes),
                TextColumn::make('included_on')->label('Inclusão')->date('d/m/Y')->placeholder('-'),
                TextColumn::make('excluded_on')->label('Exclusão')->date('d/m/Y')->placeholder('-')
                    ->description(fn (SerasaRecord $r): ?string => $r->exclusion_reason),
            ])
            ->headerActions([
                Action::make('requestSerasa')
                    ->label('Solicitar negativação')
                    ->icon(Heroicon::ShieldExclamation)
                    ->visible(fn (): bool => self::isLegalUser())
                    ->schema([
                        Textarea::make('analysis_notes')->label('Análise')->required()->rows(3),
                        FileUpload::make('evidence_path')->label('Documentos de suporte (disco privado)')
                            ->disk('private')->directory('legal/serasa')->visibility('private')
                            ->storeFileNamesIn('evidence_original_name'),
                    ])
                    ->action(fn (array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->requestSerasa($this->getOwnerRecord(), $data['analysis_notes'], $u, $data['evidence_path'] ?? null, $data['evidence_original_name'] ?? null),
                        'Negativação enviada para aprovação',
                    )),
                Action::make('skipSerasa')
                    ->label('Registrar não negativação')
                    ->icon(Heroicon::NoSymbol)
                    ->color('gray')
                    ->visible(fn (): bool => self::isLegalUser())
                    ->schema([Textarea::make('justification')->label('Justificativa')->required()->rows(3)])
                    ->action(fn (array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->skipSerasa($this->getOwnerRecord(), $data['justification'], $u),
                        'Decisão registrada',
                    )),
            ])
            ->recordActions([
                Action::make('evidence')->label('Documentos')->icon(Heroicon::PaperClip)
                    ->visible(fn (SerasaRecord $r): bool => filled($r->evidence_path))
                    ->url(fn (SerasaRecord $r): string => route('legal.serasa-evidence', $r))
                    ->openUrlInNewTab(),
                Action::make('approve')->label('Aprovar')->icon(Heroicon::CheckCircle)->color('success')
                    ->visible(fn (SerasaRecord $r): bool => $r->status === SerasaRecord::STATUS_PENDING_REVIEW && self::isLegalApprover())
                    ->schema([Textarea::make('notes')->label('Observações')->rows(2)])
                    ->action(fn (SerasaRecord $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->decideSerasa($record, true, $u, $data['notes'] ?? null),
                        'Negativação aprovada',
                    )),
                Action::make('reject')->label('Rejeitar')->icon(Heroicon::XCircle)->color('danger')
                    ->visible(fn (SerasaRecord $r): bool => $r->status === SerasaRecord::STATUS_PENDING_REVIEW && self::isLegalApprover())
                    ->schema([Textarea::make('notes')->label('Motivo')->required()->rows(2)])
                    ->action(fn (SerasaRecord $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->decideSerasa($record, false, $u, $data['notes']),
                        'Negativação rejeitada',
                    )),
                Action::make('include')->label('Registrar inclusão')->icon(Heroicon::ShieldExclamation)->color('danger')
                    ->visible(fn (SerasaRecord $r): bool => $r->status === SerasaRecord::STATUS_APPROVED && self::isLegalUser())
                    ->schema([DatePicker::make('included_on')->label('Data da inclusão')->maxDate(now())->default(now())->required()])
                    ->action(fn (SerasaRecord $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->includeSerasa($record, CarbonImmutable::parse($data['included_on']), $u),
                        'Inclusão registrada',
                    )),
                Action::make('exclude')->label('Registrar exclusão')->icon(Heroicon::ShieldCheck)->color('success')
                    ->visible(fn (SerasaRecord $r): bool => $r->status === SerasaRecord::STATUS_INCLUDED && self::isLegalUser())
                    ->schema([
                        DatePicker::make('excluded_on')->label('Data da exclusão')->maxDate(now())->default(now())->required(),
                        Textarea::make('reason')->label('Motivo')->required()->rows(2),
                    ])
                    ->action(fn (SerasaRecord $record, array $data) => $this->runLegal(
                        fn (LegalEscalationService $s, User $u) => $s->excludeSerasa($record, CarbonImmutable::parse($data['excluded_on']), $data['reason'], $u),
                        'Exclusão registrada',
                    )),
            ])
            ->emptyStateHeading('Sem registros Serasa');
    }
}
